# Games Plugin

Two game engines and a shared event layer for the Qbix platform. Games ships no games of its own — it provides the machinery, and individual games register themselves as sub-plugins through config. Built on Streams, Users and Assets.

The plugin covers turn-based and card games (chess, hearts), party and event games (caption battles, icebreakers, bingo), tournaments in five formats, and judged contests that can optionally mirror an on-chain ContestContract.

## Core Concepts

### Two Kinds of Game

The plugin holds two engines, and which one a game uses is declared in config.

| | match | activity |
|---|---|---|
| subclass | `Games_Engine` | `Games_Activity` |
| instance | `Games/game/{gameId}/{id}` | `Games/round/{gameId}/{id}` |
| shape | turns, moves, private state | prompt, submissions, votes |
| config | `"kind": "match"` | `"kind": "activity"` |
| examples | chess, hearts, poker | caption battle, trivia, bingo |

The split exists because a caption battle is not a turn-based game whose turn happens to be "everyone" and whose move happens to be "submit". Modelling it that way would make both engines worse descriptions of what they do. Everything *around* the two — events, check-in, groups, teams, voting, standings, the projector view, tournaments — is shared, and that shared layer is most of the plugin.

### What Streams Already Provides

Before reading further, it's worth knowing what this plugin deliberately does not reimplement:

| Need | Primitive |
|---|---|
| A match or a round | a stream |
| Move history, totally ordered | messages — `ordinal` is server-assigned |
| Players | participants |
| Spectators | observers (`Streams.Stream.observe`) |
| Real-time delivery | sockets, already wired in `Streams.js` |
| Cursors, live vote ticks | ephemerals — broadcast, never stored |
| Takebacks, analysis lines | forking a stream at an ordinal |
| Wagers, prizes, badges | Assets |
| Rate limiting | `Users_Quota` |
| Vote aggregation | `Users_Vote` → `users_total`, maintained by hooks |

What's left for this plugin is turn enforcement, server-side validation, private state, clocks, ratings, pairings, and the event mechanics.

### Stream Types

| Type | Name pattern | What it is |
|---|---|---|
| `Games/lobby` | `Games/lobby/{gameId}` | Where open tables are listed |
| `Games/game` | `Games/game/{gameId}/{id}` | One match |
| `Games/tournament` | `Games/tournament/{gameId}/{id}` | A bracket or a contest |
| `Games/event` | `Games/event/{id}` | The occasion — a party, a conference day |
| `Games/round` | `Games/round/{gameId}/{id}` | One playthrough of an activity |
| `Streams/image` | (auto) | A finished composite, related via `Games/photos` |
| `Games/group` | `Games/group/{id}` | Who is physically huddled together now |
| `Games/team` | `Games/team/{id}` | A persistent competitive unit |

Names always start with their type prefix, per the Streams convention. Giving each game its own type (`Games/game/chess`) means a sub-plugin declares its own defaults, messages and ephemerals in config without touching this plugin.

Game and round streams default to `writeLevel: 16` (ephemeral). Players can broadcast pointers and live ticks but cannot post messages, so `Games/move` and `Games/submit` remain the only ways state changes.

### Moves Are Messages

A move is a message on the game stream, and `streams_message.ordinal` is assigned by the server. That gives total ordering for free and makes a replay a straight read of the message log.

The move handler calls `$stream->save()` rather than `$stream->changed()`, which is a deliberate deviation from the usual Streams idiom. `changed()` posts a `Streams/changed` message alongside our own `Games/game/moved`, and we want exactly one message per move. Clients apply the diff from the message, per the standard convention; stream attributes remain authoritative on a full refresh.

### Turn Enforcement

Every state change goes through `POST Games/move`. Checking whose turn it is isn't sufficient on its own — two clients racing on the same turn both read `turn === $userId` before either writes. So the client sends the `moveCount` it believes it is moving from, and the handler rejects anything that doesn't match:

```php
$moveCount = (int)$stream->getAttribute('moveCount', 0);
if ($clientMoveCount !== $moveCount) {
    throw new Games_Exception_StaleMove(...);
}
```

The loser retries against the position it can now see. This is cheaper than `SELECT FOR UPDATE` on the hot path and also rejects a stale client replaying an old move. The surrounding transaction covers the multi-table write.

### Private State

The hardest part of card games, and the place where the obvious approaches leak.

**Participant extras are write-protected but not private.** `Streams_participant_post()` is an empty stub, so no client can write extras. But `Streams_Participant::exportArray()` returns the whole row, and both `Streams/participant/response/participants.php` and `Streams/stream/response.php?participants=N` hand every participant row to anyone with readLevel ≥ `participants` (30). Fine for team, seat, clock and score. Fatal for a hand of cards.

**The `extend` config is not a privacy boundary either.** `Streams_Stream::exportArray()` merges every extend-table field into its result at readLevel ≥ `fields` (25) unless the caller passes `$options['fields']`, and the generic stream handlers don't. Use `extend` for large *public* state — stream `attributes` is only `varchar(1023)`, which a Go board or a trick history will exceed.

So hidden state gets its own tables, registered under no `extend` config and touched by no generic handler:

- `games_player_state` — one row per (game, player). Read only by
  `Games/playerState/response/playerState.php`, which scopes to the logged-in user and takes no
  "whose hand" parameter.
- `games_secret` — one row per game: the undealt deck, the solution word, the
  hidden role assignment.

There is no "hand stream". That is the point.

**Delivery is two-channel.** `Users_Socket::emitToUser` pushes a hand for latency, but it returns `false` when the player has no clients online and queues nothing — someone backgrounded during a deal would never learn about it. So the `Games/playerState` response slot is the source of truth, and the client fetches it on load and on every reconnect, comparing `version` to detect a missed push.

**Shuffles are verifiable.** `Games::newSeed()` returns a seed and its SHA-256. The hash is committed in `Games/game/started`, the shuffle uses `Games::shuffle($deck, $seed)` rather than PHP's `shuffle()`, and the seed is revealed in `Games/game/ended`. Any player can then replay the deal and confirm the deck wasn't stacked.

### Teams and Clocks

Team membership lives in `Streams_Participant.extra['Games/team']` — server-written, publicly readable, which is exactly right for teams. `Games::balance()` sorts by rating and repeatedly assigns the next player to whichever team is weakest.

Clocks keep the deadline in a stream attribute and each player's remaining time in participant extras. Timeouts resolve two ways: lazily, when anyone loads a stream past its deadline (works with no daemon running), and eagerly via `scripts/Games/timeouts.php` on cron. `Games_Clock::expire()` re-reads inside a transaction and returns false if the phase already changed, so both paths can fire without racing.

### Tournaments

A tournament is a stream plus five tables. A **format** decides only two things — who plays whom, and who survives the round. Everything else (creating game streams, collecting results, applying scores, settling prizes) is identical across formats and lives in `Games_Tournament`.

| key | notes |
|---|---|
| `singleElimination` | byes to top seeds; ranks by how far you got, not by wins |
| `doubleElimination` | pairs by loss count rather than a fixed drop-down chart |
| `roundRobin` | circle method; Sonneborn-Berger tiebreak |
| `swiss` | top-half vs bottom-half within score groups; Buchholz tiebreak |
| `judged` | no pairings; weighted judge votes |

Round lifecycle: `pending → entering → playing → judging → revoking → settled`. Formats with games skip `judging` and `revoking` and settle when the last pairing reports. Judged formats use all six.

A tournament game carries a `tournament` attribute pointing back at its pairing. The `Streams/message/Games/game/ended` hook calls `Games_Tournament::reportResult()`, which finds the pairing, records the outcome, and closes the round if that was the last one outstanding. A casual game has no such attribute and the call returns false without touching anything — so the engine and the move handler need no knowledge of tournaments at all.

Seeding is snapshotted at entry (`games_entrant.rating`). Ratings move, and a bracket that silently reshuffles because someone played elsewhere is a bug nobody will report clearly.

### Judged Contests

The `judged` format follows the stage lifecycle of Intercoin's ContestContract: pledgers stake for weight, delegate that weight to judges, contestants produce work during a stage, judges score them, and a revoke window lets pledgers pull out at a penalty if they think the stage was rigged.

Pledges are credits and need no blockchain. A tournament may additionally set `appId`, `contract` and `contestId`, and then `Games_Contest` reads that contract through `Users_Web3` — read-only, deliberately. Nothing submits a transaction and nothing accepts a client's word that one happened. Every `Games_Contest` method returns null when the tournament isn't linked, so callers don't branch.

Two consequences worth knowing. On a linked tournament the `pledge` action is refused — pledge on chain, then `sync` — because a credits pledge there would create weight the contract doesn't know about. And `compareWinners()` reports a disagreement between our advancement and the contract's without resolving it: an off-chain judging bug and an on-chain one look identical from here, and overwriting one with the other destroys the evidence.

Ranking is on `Users_Total.value`, the weighted average, with `weightTotal` as tiebreak. Otherwise an entrant who merely attracted more judges beats one who was judged better. The revoke penalty is burned rather than redistributed — split among those who stay, and everyone still in gains from others revoking.

### Events

Two `Users_Intent` scopes, and the difference is more than duration:

- **venue** (6h) — printed at the door, redeemed by everyone. **Never completed.**
  `complete()` closes an intent; completing this one would let the first arrival
  lock out the room.
- **person** (5m) — phone to phone, redeemed once. **Completed on redemption**,
  which pushes to the scanned person's session over socket. That push is the
  mutual-interest reveal: both screens light up at once.

`games_scan` is an edge list, one row per ordered pair, direction preserved. Shared interests are snapshotted at scan time — interests change, and "you both liked X" should stay true about that evening.

**Groups and teams are different things.** A group is who is standing in this huddle, formed by scanning, lasting one round. A team persists across rounds and is joined deliberately. `Games_Group::form()` takes the *connected component* of the scan graph rather than only the people you personally scanned: in a huddle of six, one phone gets passed around and everyone ends up connected without everyone scanning everyone. It's capped, because by midnight the whole room is one component.

### Round Phases and the Projector

```
waiting → grouping → submitting → voting → over
```

The organizer drives these through `Games/play`. Timed auto-advance belongs on top of this, not instead of it — in a loud room the person with the microphone is the actual clock.

During `submitting`, the `Games/round/submitted` message carries **who submitted, never what**. Showing entries as they land makes late submitters read the early ones and converge on the same joke. `Games_Submission::exportArray()` enforces this: content is null unless the round is revealed or you're the author, and the two-truths answer key never leaves the server until the round closes.

Live vote ticks are ephemerals, and **PHP cannot send one** — the node server registers `Streams/Stream/*`, `Streams/Message/*` and `Users/emitToUser`, and ephemerals travel client→observers by design. The voting client emits `Games/round/tick` itself after `Games/vote` returns. If its socket is down the vote still counts and the projector picks it up on refresh, which is the right failure mode for a number on a wall.

`voteCount` is denormalized onto `games_submission` because the projector re-reads the ranking every second. `users_total` stays the source of truth; the column is a cache with one writer.

### Credits, Wagers and Prizes

Money moves through Assets, and three details of that API shape the code.

**`Assets::pay()` is a purchase flow, not a payment primitive.** It defaults to USD and, when the user is short on credits, initiates a Stripe charge to top them up. That's right for buying a course and wrong for joining a hand — nobody expects a card to be billed because they sat down at a table. Wagers, pledges and refunds all use `Assets_Credits::transfer()`, which throws `Assets_Exception_NotEnoughCredits` and stops.

**`Assets_Credits::spend()` has no `toUserId` — it burns.** A pot has to be somewhere, so a stake is transferred to the community and transferred back out at settlement. Both legs land in `assets_credits`, which makes the pot auditable as a ledger rather than inferred from a stream attribute.

**`transfer()` opens its own transaction.** It issues `BEGIN` when it locks the payer's balance stream, and a nested `BEGIN` implicitly commits the outer one in MySQL. So nothing in `Games_Wager` may run inside a `Streams_Stream::begin()` block: stakes are collected *before* the deal transaction opens, and the pot is settled *after* the move transaction commits.

The flow:

```
Games/start   →  Games_Wager::collect()   stakes → community, sets `pot`
                 ... deal, play ...
game ends     →  Games_Wager::settle()    pot → winners
```

`settle()` is idempotent via a `potSettled` attribute, which matters because a game can end through the move handler *and* through the clock, and both call it.

Rules worth knowing:

- A draw, an abandonment, or a game with no identifiable winner returns every
  stake. Keeping a pot because nobody won it would make abandoning the most
  profitable move available to the house.
- Team wins split the pot among the roster. Splits are floored with the remainder
  going to the first winner, so an indivisible pot doesn't leak credits.
- If the deal fails after stakes were taken, `Games/start` refunds outside the
  rolled-back transaction.
- A failed payout logs and leaves `potSettled` false rather than throwing. The
  game is legitimately over and recorded; telling a player their winning move
  failed would be worse than a retryable stuck payout.
- Tournament prizes come *out of the pledge pool* when there is one, and are
  granted by the community only when there isn't. Whether the community funds a
  prize itself is a decision that belongs in config, not implied by a code path.

Reason keys reach the user through `Assets_Credits::reasonToText()`, so they have entries in `text/Games/credits/en.json`: `Games/wager`, `Games/wager/payout`, `Games/wager/refund`, `Games/pledge`, `Games/revoke`, `Games/prize`. Without those the ledger shows raw keys.

Badges and points go through `Assets_Earned::badge()` and `assets_leader`; never write `users_total` directly, since `Users_Vote` maintains it via hooks.

### The Fantasy Group Photo

Almost all of this already existed in Streams. What's here is the assembly.

**What it reuses:**

| Piece | What it does |
|---|---|
| `Q/imagepicker` | Takes and uploads the photo — same as the invite dialog's "Take Group Photo" |
| `AI_Image.estimateFaces` | Node-side face detection (face-api.js, or tfjs) |
| `Streams/groupPhoto` | Renders the `predictions` attribute as draggable boxes; falls back to tap-and-crop; fires `onChoose` with a crop |
| `Streams/task` | The render job as a stream — `state` and `progress` attributes, progress/complete/error messages, `extend` table for the payload, readLevel 0 |
| `AI_Image::promptFace()` | Cuts one face out with the background removed |

**The QR gets passed around, and each person taps their own face.** That's the same gesture the invite flow already uses to pick a profile icon, pointed at a game. It's also what attaches a name to each crop — one phone cropping six anonymous squares produces a composite where nothing knows whose face is whose, which forecloses per-person results, "you were the wizard", and anyone wanting their own picture back afterwards.

Each claimed face is a `Streams/image` **published by that user** and related to the group photo with type `Games/face`. Seat order is relation weight, so none of it needs a table.

```
shoot        →  Streams/image + AI/Image/estimateFaces writes `predictions` pass the QR  →  each person taps their own face  →  Games/face develop      →  Streams/task  →  worker  →  composite  →  Streams/image
```

**Three ways to make the composite, and it's a real tradeoff.** Set `Games/photo/composite`:

| mode | identity | look | partial frames |
|---|---|---|---|
| `slots` | holds — no call ever sees two faces | pasted on: flat light, hard edges, no contact shadows | none |
| `diffusion` | drifts — this *is* the multi-face problem | coherent | yes |
| `hybrid` (default) | holds — faces arrive already correct | blended | yes |

`slots` cuts each face out individually and lets GD place the cutouts into fixed scenario slots. Identity survives because each model call sees exactly one face, which is the case models handle. The cost is that it looks pasted on.

`diffusion` sends the whole group photo in one `images/edits` call. Coherent, and scenarios can be generated rather than commissioned — but a model editing a six-person photo drifts faces, and people notice their own face being wrong before they notice anything else.

`hybrid` does the cutouts and the GD placement, then runs **one blending pass** over the finished composite whose job is lighting, colour and contact shadows rather than identity. The prompt tells the model the people are already correct and not to touch them. Worth knowing: `images/edits` has no strength parameter, so that's a request rather than a constraint — the pass can still drift, which is why `slots` stays available and why this is worth testing against real faces before an event rather than during one.

Batching several faces into one prompt is the tempting optimization in every mode and the one that destroys likeness.

Scenarios are base images with slots in config (`x`, `y`, `w`, `h`, optional `rotate`/`flip`). Faces scale preserving aspect and centre in the slot — stretching a face to fill a slot is instantly noticeable in a way a slightly small one isn't. Fewer people than slots leaves gaps; more drops the extras.

**Intermediate diffusion steps: yes, but only three.** OpenAI's images endpoints accept `stream: true` with `partial_images` up to 3. The AI plugin's stock adapters don't pass it, so this needs the partial-image patch (`AI.zip` — `supportsPartials()` plus an `onPartial` option on `AI_Image`). With it, `scripts/Games/render.js` is an `ai.generate()` call; without it the adapter never calls `onPartial`, no frames go out, and the client animates blind — which is also what happens on Google's nanobanana path, since it returns one finished image and nothing before it.

**Which adapter does what:**

| adapter | reference images | intermediate frames |
|---|---|---|
| `openai` (gpt-image-2.5-sunburst) | yes | yes, 3 — best editing precision |
| `openai` (gpt-image-2.5-flare) | yes | yes, 3 — faster, lower cost |
| `openai` (gpt-image-2) | yes | yes, 3 |
| `openai` (gpt-image-1) | yes | yes, 3 |
| `openai` (dall-e-2/3) | yes | no — falls back to a plain request |
| `google` (Gemini / nanobanana) | yes, up to 5 | no |
| none installed | oval-crop fallback | no |

Every composite mode works on every adapter. `google` just never emits a frame before the last one, so the client animates blind — which is what the blur decay is built to survive, and identical to what happens on a DALL·E model or with the AI plugin absent. Branch on `supportsPartials()`, never on the adapter name.

Every combination of `composite` × `nodeWorker` terminates: `slots` always finishes in PHP; `hybrid` and `diffusion` hand the last pass to node when `nodeWorker` is true and run it in PHP otherwise.

Two things confirmed against OpenAI's streaming reference. The edit stream emits `image_edit.partial_image` with `b64_json` and a 0-based `partial_image_index`, then `image_edit.completed`. And **only the gpt-image family streams** — DALL·E 2 and 3 have no streaming mode at all, so `Games/photo/model` defaults to `gpt-image-2.5-sunburst` (the editing-optimized variant of the gpt-image-2.5 family). Set it to a DALL·E model and the adapter falls back to a plain request rather than failing, which means the symptom is silence rather than an error. `gpt-image-2.5-flare` is faster and cheaper but optimized for generation rather than editing; for the blending pass in hybrid mode, sunburst's editing precision matters more than speed.

Three frames over eight seconds is a slideshow, which is exactly why the client-side blur decay exists — it carries the time between them. fal.ai gives every diffusion step if you deploy the endpoint yourself, which would make the animation continuous rather than interpolated.

**Two transports, and they aren't the same one.** SSE appears once, on the upstream leg, because that's how OpenAI streams and there's no alternative offered. Everything facing a phone is the ordinary Qbix socket.

```
OpenAI  --SSE-->  node worker  --websocket-->  phone
                       |
                       +-- task attribute --> everyone else in the room
```

Partials go to the phone via `Users.Socket.emitToUser`, picked up with `Q.Socket.onEvent('Games/photo/partial')`. No browser opens an EventSource, and nothing goes through Streams: a base64 partial is 100KB+ and `streams_message.instructions` is `varchar(8191)`. Everyone else in the room only needs the progress number, which is a task attribute and rides the normal `Streams/task/progress` message.

So the render is two workers, and the split is narrow: PHP does the cutouts and the GD placement, then leaves the task staged at `harmonize` or `diffusion`; `scripts/Games/render.js` does the pass that streams. Node hands the finished bytes back through `Games/finishRender` rather than writing streams itself, so `Q_Image::save`, the icon sizes, the relation and the `Games/round/photo` message stay in one place. Set `nodeWorker: false` to do the pass in PHP and lose the partials — the animation is built to survive that.

**There is no job table and no polling endpoint.** A render is a `Streams/task` stream related to its round with type `Games/renders`. Progress is an attribute; `$task->changed($userId, false, 'Streams/task/progress')` posts the message, and the phone does `task.onAttribute('progress')`. `Games_Photo::claimTask()` writes `assigned` and re-reads, so a racing worker finds it taken — coarser than a row lock, and adequate because a duplicate render costs money and a moment rather than correctness. A failure returns the task to `unassigned` while attempts remain.

**The AI plugin is optional.** Without it, cutouts fall back to a centre crop with a soft oval mask, and face detection simply produces no `predictions` — which `Streams/groupPhoto` already handles by asking people to tap. And the photo isn't the game: with no pipeline at all this degrades to a caption battle, which is also the right way to test the huddle mechanic before commissioning art.

**The develop animation is doing real work.** A render produces a handful of progress updates over several seconds, so without something carrying the time between them it reads as a spinner with a picture at the end. Four parts:

1. Blur decays exponentially toward a floor and never reaches it. Ease-to-target
   *freezes* on arrival; decay-to-floor doesn't, so a job stuck on face 4 of 6
   still visibly moves. The floor drops as progress arrives.
2. Frame zero is the real group photo at maximum blur dissolving into the fantasy
   version — transformation rather than loading, filling the dead first second.
3. Two stacked layers cross-fade. A hard swap pops even at high blur because the
   colour mass shifts at once.
4. `saturate` 0.35→1 and `sepia` 0.55→0 on the same filter string, so free.

Layers are small and upscaled; `blur(40px)` on a 1024px image stutters on mid-range Android, which is most of a party.

**Phases are declared, not hardcoded.** This game inserts a `shooting` phase between `grouping` and `submitting` by overriding `Games_Activity::phases()`. Opening captions while photos are still rendering lets the first group to finish set the tone for everyone.

## Meeting People Is the Game

Scanning someone does three things at once, and the third is the point.

1. **You become contacts.** `Users_Contact::addContact` both ways, labelled with
   the occasion. The deck's premise is "solid reasons to stay in touch"; a scan
   that produces only a game score doesn't deliver that.
2. **Shared interests surface**, snapshotted at scan time so "you both liked
   jazz" stays true about that evening.
3. **A scene gets suggested, built from what you share.** Two people who both
   picked scuba and jazz get a scene about scuba and jazz — a better joke than a
   generic throne room, and the reason to go find a third person rather than stop
   at two.

**Scenes are cached by the interest set, not by the people.** The same pair of interests produces the same scene at every event forever, so the LLM is called once per distinct combination across the whole platform rather than once per group. Combinations recur far more than groups do. Group size is folded into the key — a duet and a heist crew want different rooms — and capped at 6, past which the scene stops depending on the exact number.

`Games/scan` looks up only; it never generates. Both phones are waiting at that moment and an LLM call there makes meeting somebody feel slow. Warm the cache beforehand:

```bash
php scripts/Games/warmScenarios.php --publisherId=... --hostStreamName=...
```

Singles first, then pairs — singles are what `suggest()` falls back to and there are few enough to always finish; pairs are where the combinatorics start.

## Prize Classes

Entries compete **within their size class**, not against each other.

| class | size | multiplier |
|---|---|---|
| solo | 1 | 1 |
| pair | 2 | 2 |
| trio | 3 | 3.5 |
| crew | 4–5 | 5 |
| ensemble | 6+ | 8 |

Six people agreeing on one caption is harder, funnier, and took more of the evening than two people agreeing. Multipliers are superlinear on purpose: a fourth person is harder to recruit than a third, so the reward has to rise faster than the difficulty or nobody bothers past three. That makes the winning move "go and meet somebody else," which is what the event was for.

`entrantCount` is stored on the submission rather than derived at scoring time — derive it later and you get the wrong answer once somebody leaves the group.

## Editing the Prompt

Some variants let a group write their own scene, up to `promptEdits` times. Everything passes moderation first.

**What the moderator is actually for:** a group that can rewrite its own scene will eventually write something that embarrasses one of its own members, and that member is standing right there and didn't get a vote on the wording. Brand safety is a side effect. The test in the prompt is "would the least comfortable person in the picture be fine with it."

Three things worth knowing:

- **A rejection spends an edit.** Otherwise the budget does nothing — a group
  would just retry until something passed.
- **Picking a suggested scene is free**, because it already passed when it was
  written.
- **No model means no editing.** `Games_Moderation::check()` refuses rather than
  waving prompts through. "The moderator was offline" isn't reassuring to the
  person whose face ends up in the picture.

The edit budget is finite for the same reason: unlimited retries against a moderator is a search for the phrasing that slips through, not a game.

## Consent to Appear

A yes/no switch isn't what anyone wants. A musician will happily appear in a scene about music and not in one about their divorce, and that distinction is the whole negotiation. So a consent carries `requirePrompt` — what a scene has to be about — and a `threshold`. A proposed scene is scored against those terms and refused below it, before anything is generated.

```
POST Games/consent  action=offer  requirePrompt="music, performance, touring"  threshold=0.7
```

- **Unconditional consent** is just an empty `requirePrompt` — then it's a lookup
  and costs nothing.
- **When the scorer is unavailable, a conditional consent refuses.** A consent
  whose conditions can't be checked isn't a consent, and the cost of guessing
  wrong is someone's face in a picture they didn't agree to.
- **An organizer can record a consent** for someone who agreed in person, and can
  narrow it, but can't widen it. Otherwise "consent" recorded by an organizer is
  a permission they granted themselves.
- **Withdrawal always works.** A consent you can't revoke isn't one.
- Caption review comes with it, per the deck's celebrity flow — approval by the
  person, not automated moderation, which either misses things or flattens the
  humour that makes people share.

This is a gate, not moderation. "Did this person agree to be in *this* picture" is a different question from "is this picture acceptable," and they have different right answers when they disagree.

## Configuring a Programme

The deck's two axes, as config rather than as separate code paths.

**Purpose** — `teamBuilding`, `eventNetworking`, `conferenceEngagement` — sets a default game selection and whether rounds use teams or reshuffle. It's a default, not a filter: an organizer who wants trivia at a team-building day gets trivia.

**Modality** — `inPerson`, `livestream`, `hybrid` — is mechanical rather than cosmetic, and this is the part that matters. Scanning and group photos both require people to be in a room. Remote attendees have neither, so modality picks where faces come from:

| modality | scanning | faces from | grouping |
|---|---|---|---|
| `inPerson` | yes | group photo, QR passed around | scan graph |
| `livestream` | no | avatars | assigned |
| `hybrid` | yes | `auto` — avatar if they have one, tapped face otherwise | scan graph |

Set `modality` on the host stream and `Games_Photo::faceSource()` reads it.

**Avatars as a face source** is what makes the non-in-person modalities work at all rather than degrade. An avatar that's already been through `AI/faces` is a forward-facing cutout on transparency — exactly what a scenario slot wants — so it goes straight into the composite. Running it through the model again would cost money to make the likeness slightly worse. One without the cutout falls through `cutout()` as usual, so this works whether or not `AI/faces/enhance` was ever turned on.

## Who Starts a Game

Two entry points, and the second is the interesting one.

**An organizer**, through `Games/play` on any host stream they can manage. This is the party case: someone with a microphone opens a round, drives the phases, closes it.

**A tournament**, through its pairings. `Games_Tournament::createGameFor()` branches on the game's `kind`: a match game gets a `Games/game` stream with turns, an activity game gets a `Games/round` with submissions and voting. The bracket never learns which engine settled the pairing — both report back through the same `reportResult()` path, one via `Games/game/ended` and the other via `Games/round/closed`.

That's what makes brackets work for the whole catalog rather than only chess-shaped games. A single-elimination bracket of caption battles is a configuration, not a feature.

```
tournament round
   ├── pairing → Games/game/chess/...        (match: turns, moves)
   └── pairing → Games/round/captionBattle/… (activity: submit, vote)
                        ↓
              both → Games_Tournament::reportResult()
```

Ranking follows from the format — Elo for matches, points and tiebreaks for Swiss and round robin, placement for elimination — and `games_standing` keeps a row per entrant per event so trajectory across a series is one indexed read.

## Screens and Tools

Every route is under `Games/`, so a host app's URL space stays its own.

| Route | What it shows |
|---|---|
| `Games` and `Games/lobby/:gameId` | the picker of games, or the open tables of one game, with a button to open a table |
| `Games/play/:gameId/:publisherId/:roundId` | a round, for a player |
| `Games/game/:gameId/:publisherId/:gameStreamId` | a table of a match game |
| `Games/screen/:publisherId/:roundId` | the projector view of a round — no login |
| `Games/bracket/:publisherId/:tournamentId` | live bracket |
| `Games/standings/:publisherId/:hostId` | leaderboard with trajectory |
| `Games/event/:publisherId/:hostId` | the event's Games page: its rounds, standings and tournaments |
| `Games/tournaments` and `Games/tournament/:publisherId/:tournamentId` | the list of tournaments, and one with its entry, withdrawal and bracket |
| `Games/scan/:token` | redeeming someone's code |
| `Games/consent/:publisherId/:hostId` | what a person agrees to for photos at an event |
| `Games/photo/...`, `Games/face/...`, `Games/gallery/...` | the group photo, claiming a face, and the gallery |

| Tool | Notes |
|---|---|
| `Games/host` | the card for a host app's page: the open round, the result for a while after it closes, earlier rounds, and the controls to open the next. Options `publisherId`, `hostStreamName`, `pastShown` (3), `pollMs` (8000). the config value `Games.host.resultsMinutes` sets how long a closed round stays on the card (30) |
| `Games/round` | a round's phase bar and the tool of its game |
| `Games/caption`, `Games/twoTruths`, `Games/duel`, `Games/bingo` | the games of the activity engine, each a tool that draws its own phases |
| `Games/scan` | the page that redeems a person code, and the list of people you have met |
| `Games/lobby` | open tables of a game, and a button to open one |
| `Games/bracket` | rounds as columns, patched in place from `Games/tournament/round` — a projector left running for hours shouldn't flash the whole bracket on every result |
| `Games/standings` | shows movement, not just rank |
| `Games/photo` | shoot, claim, develop |
| `Games/teams` | roster with rebalance |
| `Games/board` | hosts a match game, by drawing the tool its config names |

All take `big: true` for projector mode. The bracket renders Swiss and round robin as a grid rather than a tree, because that's what they are.

Pages are rendered by a content handler and a view under `views/Games/content/`, and a page script in `web/js/Games/` reads what the handler set with `Q_Response::setScriptData('Q.Games.x', ...)`. In PHP, `Games::text($keys, $default)` gives an escaped label from `text/Games/content/en.json` and `Games::url($action, $fields)` builds a route URL.

## HTTP Actions

| Action | Method | Purpose |
|---|---|---|
| `Games/game` | POST | Open a table |
| `Games/start` | POST | Deal and begin a match |
| `Games/move` | POST | Make a move |
| `Games/playerState` | GET | Fetch your own private state |
| `Games/teams` | POST | Assign or rebalance teams |
| `Games/tournament` | POST | Create a tournament |
| `Games/enter` | POST | Enter or withdraw |
| `Games/stage` | POST | Director control over a tournament round |
| `Games/judge` | POST | Cast a weighted judge score |
| `Games/pledge` | POST | Pledge, delegate, revoke, or sync |
| `Games/checkin` | POST | Redeem the venue code |
| `Games/intent` | POST | Mint the venue code (managers) or your own person code (attendees) |
| `Games/scan` | POST | Redeem someone's person code |
| `Games/play` | POST | Open and advance an activity round |
| `Games/submit` | POST | Submit an entry |
| `Games/vote` | POST | Vote on an entry |
| `Games/photo` | POST | Take the group photo, or start the render |
| `Games/face` | POST | Claim your own face on a group photo |
| `Games/finishRender` | POST | Internal — node returns a finished composite |
| `Games/lobby` | GET | Open tables |
| `Games/screen` | GET | The projector view, no login |

Action names contain no slashes, per the Q dispatch rules.

## Tables

| Table | Holds |
|---|---|
| `games_player_state` | Private per-player state. Never exported. |
| `games_secret` | Hidden shared state — deck, solution, roles. |
| `games_rating` | Elo per (userId, gameId), K scaled by deviation. |
| `games_result` / `games_played` | Finished matches, indexed two ways. |
| `games_tournament` | The bracket's configuration and state. |
| `games_entrant` | Competitors, seeds, scores, placement. |
| `games_tournament_round` | Rounds and their time windows. |
| `games_pairing` | Matches within a round. |
| `games_pledge` | Pledges and delegated judging weight. |
| `games_scan` | Who met whom, at which event. |
| `games_submission` | Entries, ranked for the projector. |
| `games_standing` | One row per entrant per event, for trajectory. |

Tournament rounds are `Games_TournamentRound` rows, deliberately namespaced so they don't collide with the `Games/round` stream type, which is an activity playthrough. Different things at different levels.

## Installing

```bash
php platform/scripts/models.php --plugin=Games   # generates classes/Base/Games/*
php scripts/Q/install.php --plugin Games         # runs 1.0, 2.0, 3.0 and 5.0-Games.mysql, or 5.0-Games.sqlite on SQLite
```

The generated classes in `classes/Base/` are committed with the plugin, so run the first command again only after the schema changes.

The plugin version in `config/plugin.json` has to be at least that of the newest script, because the installer skips scripts newer than the plugin. Games ships a SQLite schema, but `Users_Quota::check()` uses MySQL-only SQL, so submissions and photos need MySQL or a SQLite port of the quota query.

The Metrics plugin is optional. When it is among the app's plugins, `Games/checkin` records the arrival against the event's tracker; when it is not, the check-in works without attribution.

Base classes are generated from the schema. Never edit `classes/Base/Games/`; the thin subclasses in `classes/Games/` are where behaviour goes.

Optional cron:

```
* * * * * php /path/to/app/scripts/Games/timeouts.php   # expire match clocks
* * * * * php /path/to/app/scripts/Games/rounds.php     # advance judged stages
```

During an event, run one or more render workers:

```
php scripts/Games/render.php --loop     # cutouts and compositing node scripts/Games/render.js           # the streaming pass
```

Only needed when `Games/photo/mode` is `queue`, which it should be for anything with people standing around waiting.

Neither is required. `timeouts.php` covers correspondence games where both players closed the tab; the lazy path handles anything somebody loads. `rounds.php` is only needed for judged formats, whose transitions are purely on the clock.

## Notes

`LLM.md` in this directory is the coding primer — the same material at implementation depth, with the exact API shapes and a table of the mistakes that are easy to make here.

The `Media` plugin contains earlier prototypes at `web/js/tools/games/` (quickdraw, teams, whiteboard) plus a `Media/games/post.php` handler that hardcodes its game list. The whiteboard is worth keeping as a canvas layer for a real-time sub-plugin; the handler is superseded by this plugin.
