# Games Plugin — LLM Coding Primer

Supplement to the Q Framework, Users, Streams, and Assets primers. Covers the
turn engine, the sub-plugin contract, team balancing, private state for card
games, clocks, and results.

The Games plugin ships no games. It provides the engine; each game is a
separate plugin that registers a class in config.

---

## 1. What Streams Already Gives Us

Before writing anything, know what not to rebuild:

| Need | Already provided by |
|---|---|
| A match | a stream, `Games/game/{gameId}/{id}` |
| Move history, totally ordered | messages — the ordinal is server-assigned |
| Players | participants |
| Spectators | observers (`Streams.Stream.observe`) |
| Real-time delivery | sockets, already wired in `Streams.js` |
| Cursors, hover, thinking indicators | ephemerals — broadcast, never stored |
| Takeback and analysis lines | forking at an ordinal |
| Team membership, seat, clock | `Streams_Participant.extra` |
| Wagers, payouts, badges | Assets |
| Lobby, invites, access | Streams categories and invites |

What's left for this plugin: turn enforcement, server-side move validation,
private state, clocks, ratings, team balancing, and a results index.

---

## 2. Naming

```
type:  Games/game/chess
name:  Games/game/chess/{id}
```

This satisfies the Streams rule that a name starts with its type prefix, and it
gives every game its own type — so a sub-plugin declares its own `defaults`,
`messages`, and `ephemerals` in config without touching this plugin. `Games::gameId()`
pulls `chess` back out of either the type or the name.

Lobbies are `Games/lobby/{gameId}` category streams, published by the community.
Games relate to their lobby with relation type `Games/game`.

---

## 3. The Sub-Plugin Contract

Register in config. Config merge rules do the whole registration:

```json
{
  "Games": {
    "games": {
      "chess": {
        "engine": "Chess_Engine",
        "tool": "Chess/board",
        "players": { "min": 2, "max": 2 },
        "turnOrder": "sequential",
        "teams": false,
        "hidden": false,
        "clock": { "initial": 600, "increment": 5 }
      }
    }
  }
}
```

Then subclass `Games_Engine` and implement two methods:

```php
class Chess_Engine extends Games_Engine
{
    function setup(array $userIds, array $teams, $seed) {
        return array(
            'state' => array('fen' => self::START_FEN),
            'private' => array(),      // chess has no hidden state
            'secret' => array(),
            'turn' => $userIds[0]
        );
    }

    function apply(array $state, $userId, array $move, array $private, array $secret) {
        // throw Games_Exception_IllegalMove if it isn't legal
        $fen = self::applySan($state['fen'], $move['san']);
        return array(
            'state' => array('fen' => $fen),
            'turn' => self::opponent($userId),
            'over' => self::isMate($fen),
            'content' => $move['san'],
            'public' => array('san' => $move['san'])
        );
    }
}
```

An engine is pure. It gets state, returns state. No database, no messages, no
`$_REQUEST`. Everything that persists is decided in `Games/move/post.php`, which
means there is one place to audit when something writes state it shouldn't, and
engines are testable without a stream.

Optional overrides: `legalMoves()` for hints and bots, `timeout()` for games
where running out of time passes the turn instead of forfeiting, `visible()` for
public state that still needs per-seat redaction (a face-down river card).

---

## 4. Private State — the Part That Needs Care

**Participant extras are write-protected but not private.** `Streams_participant_post()`
is an empty stub, so no client can write extras. But `Streams_Participant::exportArray()`
returns the whole row, and both `Streams/participant/response/participants.php`
and `Streams/stream/response.php?participants=N` hand every participant row to
anyone with readLevel ≥ `participants` (30). Extras are readable by the whole
table.

Use them for: team, seat index, clock remaining, visible score, connection status.
Never for: cards, roles, secret words.

**`extend` isn't a privacy boundary either.** `Streams_Stream::exportArray()`
merges every extend-table field into its result at readLevel ≥ `fields` (25),
unless the caller passes `$options['fields']` — and the generic stream handlers
don't. You can gate specific fields behind the type's `permissions` config, but
the default is exposure, and one handler that forgets is a whole table's hands.

Use `extend` for: large **public** state. Stream `attributes` is `varchar(1023)`,
which a Go board or a full trick history will exceed.

**So hidden state gets its own tables**, registered under no `extend` config and
touched by no generic handler:

- `games_player_state` — one row per (game, player). Read only by `Games/playerState/response/hand.php`,
  which scopes to the logged-in user and takes no "whose hand" parameter.
- `games_secret` — one row per game. The undealt deck, the solution word, the
  hidden role assignment. Read by nobody; the engine gets it passed in.

### Two-channel delivery

```
write games_player_state row  ──┬──> Users/emitToUser socket push   (fast path)
                        └──> Games/playerState response slot        (source of truth)
```

`Users.Socket.emitToUser` iterates `Users.User.clientsOnline(userId)` and returns
`false` if that's empty. It queues nothing. A player who was backgrounded during
a deal will never receive the push, so the client fetches `Games/playerState` on load
and on every reconnect, and compares `version` to what it last saw. The push is
a latency optimization, not the delivery mechanism.

### Verifiable shuffles

`Games::newSeed()` returns a seed and its sha256. Commit the hash in the
`Games/game/started` message, shuffle with `Games::shuffle($deck, $seed)` rather
than PHP's `shuffle()`, and reveal the seed in `Games/game/ended`. Any player can
then replay the deal and confirm the deck wasn't stacked. Costs one column and
buys the answer to "how do I know the server dealt fairly", which comes up the
first time real money is on the table.

---

## 5. Turn Enforcement and Concurrency

Every state change goes through `POST Games/move`. Game streams default to
`writeLevel: 16` (ephemeral) — players can broadcast pointers and thinking
indicators but cannot post messages, so the server stays the only mover.

The turn check alone isn't enough. Two clients racing on the same turn both read
`turn === $userId` before either writes. The fix is an optimistic token: the
client sends the `moveCount` it believes it's moving from, and the handler
rejects anything that doesn't match the stored attribute.

```php
$moveCount = (int)$stream->getAttribute('moveCount', 0);
if ($clientMoveCount !== $moveCount) {
    throw new Games_Exception_StaleMove(...);
}
```

The loser retries against the position it now sees. This is cheaper than
`SELECT FOR UPDATE` on the hot path and it also rejects a stale client replaying
an old move. The surrounding transaction (`Streams_Stream::begin()` with the
shard from `$begin->shard(null, $criteria)`) covers the multi-table write.

**One message per move, deliberately.** The handler calls `$stream->save()`, not
`$stream->changed()`. `changed()` would post a `Streams/changed` alongside our
`Games/game/moved`, and we want the ordinal sequence to *be* the move sequence so
a replay is a straight read of the message log. Clients apply the diff from
`Games/game/moved` per the standard Streams convention; attributes stay
authoritative on a full refresh.

### Write order

Private state is written before the move is announced. If the request dies
mid-way, a player holding cards nobody announced is recoverable; an announced
move whose cards never landed is not.

---

## 6. Teams

Team membership lives in `Streams_Participant.extra['Games/team']` — server-written
only, publicly readable, which is exactly right for teams.

`Games::balance($userIds, $gameId, $count)` sorts players by `games_rating`
descending and repeatedly assigns the next one to whichever team is currently
weakest. Greedy, one pass, good enough in practice and easy to explain to
players, which matters more than optimal for a pickup game.

The `Streams/participants` tool has no filter on extras, so a `Games/teams` tool
composes `Streams/avatar` per slot rather than wrapping it. Drag between slots
posts to `Games/teams` (server re-validates the gap against
`Games/balance/maxTeamGap`).

---

## 7. Clocks

Deadline in a stream attribute, per-player remaining in participant extras.
Timeouts resolve two ways:

- **Lazily** — whoever loads the stream after `deadline` triggers the timeout.
  Works with no daemon running, which is the case that matters for a small
  deployment.
- **Eagerly** — a `Games/timeouts` CLI script on cron, for games where nobody
  may be watching when the clock expires.

Both paths call `$engine->timeout()`, which forfeits by default.

---

## 8. Results and Ratings

`games_result` indexes finished matches by `(gameId, endedTime)`. `games_played`
indexes them by `(userId, gameId, endedTime)`, because "my recent games" across
streams is a query you can't afford to answer by scanning streams.

`games_rating` holds Elo per (userId, gameId), with K scaled by the stored
deviation so new players converge quickly. The deviation and volatility columns
are there so Glicko-2 can replace the update rule without a migration. Don't reach for `Users_Total`
— that's vote aggregation, auto-maintained by `Users_Vote` hooks, and writing to
it directly is a documented mistake.

---

## 9. Real-Time

Ephemerals for anything that shouldn't survive: pointer position, drag preview,
thinking indicator, drawing strokes in a quickdraw-style game. Declared per type
under `ephemerals`, require writeLevel ≥ 16, never hit the database.

A real-time game is a turn-based game whose turn is "everyone, until the buzzer":
strokes go out as ephemerals, one `Games/game/moved` message lands at round end
with the scored result.

---

## 10. Common Mistakes

| Wrong | Right |
|---|---|
| Cards in `Streams_Participant.extra` | Every participant can read every extra — use `games_player_state` |
| Hidden state in an `extend` table | `exportArray()` merges extend fields at readLevel 25 — separate table |
| Trusting `emitToUser` to deliver | Returns false when offline and queues nothing — client re-fetches `Games/playerState` |
| Turn check without a concurrency token | Both racers pass — compare `moveCount` |
| `$stream->changed()` after a move | Posts an extra message and breaks ordinal-as-move-number — `save()` then `post()` |
| Engine writing to the database | Engines are pure; only `Games/move/post.php` persists |
| A `userId` parameter on `Games/playerState` | Scope to `Users::loggedInUser()` and nothing else |
| `shuffle()` for the deck | `Games::shuffle($deck, $seed)` — otherwise the deal can't be verified |
| Public state over ~800 bytes in attributes | `attributes` is varchar(1023) — use an extend table |
| Writing `users_total` for ratings | `games_rating`; `Users_Total` is auto-maintained by vote hooks |
| `Assets::pay()` for a wager | It Stripe-charges when credits are short — use `Assets_Credits::transfer()` |
| `Assets_Credits::spend()` to escrow | No `toUserId` — it burns; transfer to the community instead |
| Calling Assets inside a Streams transaction | `transfer()` opens its own; nested BEGIN implicitly commits the outer |
| Keeping the pot when a game is abandoned | Refund every stake, or abandoning becomes the house's best move |
| Granting prize credits when a pledge pool exists | Pay out of the pool; `grant()` mints and inflates the ledger |
| Reseeding a running bracket from live ratings | `games_entrant.rating` is a snapshot taken at entry |
| Ranking judged entrants by `weightTotal` | Rank on `value`, the weighted average; `weightTotal` is the tiebreak |
| Accepting a credits pledge on a contract-linked contest | Refuse it — sync from the chain instead, or the weights disagree |
| Branching on whether a tournament is on-chain | `Games_Contest` methods return null when it isn't; just call them |
| Resolving a winner disagreement automatically | `compareWinners()` reports; the organizer decides |
| Redistributing the revoke penalty to remaining pledgers | Burn it, or they gain from each other revoking |
| Removing an entrant row mid-tournament | Set status `withdrawn` — removing it leaves dangling pairings |
| Completing the venue intent on check-in | It's redeemed by everyone; completing locks out the room |
| Sending an ephemeral from PHP | No such node method — the client emits it after the POST returns |
| Broadcasting submission content during `submitting` | Who, not what, or everyone converges on the first joke |
| Trusting a client's bingo square claim | Derive squares from `games_scan`; the evidence is the game |
| Requiring a complete scan graph to form a group | Use the connected component — one phone gets passed around |
| Generating an activity prompt per request | Once at round open, stored on the stream, or the projector disagrees |
| Letting a group vote for its own entry | `canVote()` forbids it, or the biggest group wins by headcount |
| Batching faces into one image prompt | One call per face — batching is what destroys likeness |
| Building a job table | `Streams/task` is one: `state`/`progress` attributes, readLevel 0, extend payload |
| Polling a render endpoint | `$task->changed(..., 'Streams/task/progress')`; client uses `onAttribute` |
| Reimplementing camera and face cropping | `Q/imagepicker` + `Streams/groupPhoto` already do it |
| Cropping everyone's face from one phone | Pass the QR — each person taps their own, so crops have owners |
| Rendering a composite inside the request | Six faces is six model calls; enqueue and let the worker do it |
| Pushing develop frames through Streams | `instructions` is varchar(8191); a base64 partial is 100KB+ |
| Easing the develop blur to a target | It freezes on arrival — decay toward a floor it never reaches |
| Keeping uploaded face crops after rendering | Delete them; they are photographs of people at a party |
| Adding a phase to the round handler for one game | Override `Games_Activity::phases()` |
| `Q::text('Games/content', ...)` to look up a label | It only interpolates and escapes. `Games::text($keys, $default)` in a view, `Games::textPlain()` where escaping is wrong |
| `Q_Uri::url('Games/tournament/pub/id')` | It wants a URI array or `"Module/action field=value"`. `Games::url($action, $fields)` builds one |
| `Streams::related($user, $pub, $name, true, 'Streams/interests')` | The type goes in `$options['type']`; the fourth argument is `$isCategory` |
| Listing relations of a user-published stream with `Streams::related()` | It returns only streams the category's publisher published. Use `relationsOnly`, then `Streams::fetch()` per publisher |
| `Q_Response::setScriptData('Games.x', ...)` | The key is the JS path, `Q.Games.x`, which a page script reads as `Q.Games.x` |
| `$_REQUEST['gameId']` for a route field | Route fields come from `Q_Dispatcher::uri()` |
| A plugin JS file with no `Q.plugins.Games` | `{{Games}}` in a tool or script URL does not expand, and the tool's files 404 |
| Listing every entrant row of a tournament | `Games_Tournament::entrants()` leaves out `withdrawn` rows; count, seed and place from it |
| Letting a client read the answer key of a round that is still open | `exportArray()` takes `answers` only from the handler of a finished round |
| `Games/lobby` stream with write level 10 | Players publish their own tables into it, which needs relate (23) |
| One tool that draws the game and hosts it | `Games/board` reads the tool named in the game's config; a config that names `Games/board` is refused |

---

## 11. Installing

```bash
php platform/scripts/models.php --plugin=Games   # generates classes/Base/Games/*
php scripts/Q/install.php --plugin Games         # runs 1.0, 2.0, 3.0 and 5.0-Games.mysql, or 5.0-Games.sqlite on SQLite
```

Base classes are generated from the schema. Never edit `classes/Base/Games/`;
the thin subclasses in `classes/Games/` are where behaviour goes.

Add to cron for eager clock expiry:

```
* * * * * php /path/to/app/scripts/Games/timeouts.php
```

Optional — the lazy path in `Games_Clock` already handles any game somebody
loads, which is most of them. The cron covers correspondence games where both
players have closed the tab.

---

## 12. Tournaments

A tournament is a stream (`Games/tournament/{gameId}/{id}`) plus five tables.
The stream carries title, access, chat and participants; the tables carry the
bracket, which has to be sorted and queried and will not fit in `attributes`.

### Pairings and advancement are separate

A format decides two things: who plays whom, and who survives. Everything
else — creating game streams, collecting results, applying scores, settling
prizes — is identical whether the round is a chess bracket or a design contest,
and lives in `Games_Tournament`.

That split is what lets Intercoin's ContestContract fit without a parallel
system. A ContestContract stage has no pairings at all: every contestant
produces work, judges score them, the top few advance.
`Games_Tournament_Format_Judged` returns an empty pairing list and decides
survival from weighted votes, and the round machinery does not notice.

### Formats

| key | class | notes |
|---|---|---|
| `singleElimination` | `..._SingleElimination` | byes to top seeds; ranks by how far you got, not by wins |
| `doubleElimination` | `..._DoubleElimination` | pairs by loss count rather than a fixed drop-down chart |
| `roundRobin` | `..._RoundRobin` | circle method; Sonneborn-Berger tiebreak |
| `swiss` | `..._Swiss` | top-half vs bottom-half within score groups; Buchholz tiebreak |
| `judged` | `..._Judged` | no pairings; weighted judge votes; the ContestContract shape |

Registering a new one is a config entry and a subclass, same as a game.

### Round lifecycle

```
pending → entering → playing → judging → revoking → settled
```

Formats with games skip `judging` and `revoking` and settle when the last
pairing reports. Judged formats use all six, and the windows are the
ContestContract's: work, then judging, then a period where pledgers can pull
out at a penalty if they think the stage was rigged, then settlement.

The revoke penalty is burned rather than redistributed. If it were split among
the pledgers who stayed, everyone still in would have a reason to want others
to revoke, which is the opposite of what the window is for.

### How a game result reaches its bracket

A tournament game carries a `tournament` attribute pointing back at its pairing.
`Streams/message/Games/game/ended` fires `Games_Tournament::reportResult()`,
which finds the pairing, records the outcome, and closes the round if that was
the last one outstanding. A casual game has no such attribute and
`reportResult()` returns false without touching anything — so the engine and the
move handler need no knowledge of tournaments at all.

The hook swallows its own exceptions and logs. A bookkeeping failure must not
roll back a finished game: a missing result can be entered by hand from the
message log, an unplayable game cannot.

### Judging

Weight comes from pledges. A pledger delegates their weight to a judge; that
judge's vote carries the sum delegated to them, and a judge holding nothing
cannot vote. Votes go through `Users_Vote`, so `Users_Total` maintains the
aggregate — never compute it by hand.

Ranking is on `Users_Total.value`, the weighted average, not `weightTotal`.
Otherwise an entrant who merely attracted more judges beats one who was judged
better. `weightTotal` is the tiebreak.

The `Games/tournament/judged` message announces that a judge voted, not what
they scored. Judges watching each other's scores mid-stage turns a contest into
a coordination game, which is the failure the revoke window exists to punish.

### Blockchain is optional

All of the above runs in PHP and Streams on credits. Nothing requires a chain.

A tournament may additionally set `appId`, `contract`, and `contestId`, and then
`Games_Contest` reads that contract through `Users_Web3`. Read-only,
deliberately — nothing submits a transaction, and nothing accepts a client's
word that one happened. If a pledge exists on chain, we find it by reading the
contract:

```php
$result = Games_Contest::syncPledges($tournament);   // null when off-chain
// array('imported' => 12, 'skipped' => array('0xabc…'))
```

Every method on `Games_Contest` returns null when the tournament isn't linked,
so callers don't branch on it. `read()` swallows RPC failures and logs — a
contest that runs off-chain must not break because a node is down.

Consequences worth knowing:

- On a linked tournament the `pledge` action is refused. Pledge on chain from
  your own wallet, then `sync`. A credits pledge there would create weight the
  contract doesn't know about.
- Pledgers with no linked wallet are skipped by `syncPledges`, not guessed at.
  They can link one and be picked up on the next sync.
- `compareWinners()` reports a disagreement between our advancement and the
  contract's; it does not resolve it. An off-chain judging bug and an on-chain
  one look identical from here, and overwriting one with the other destroys the
  evidence.
- Imported amounts are scaled down by `Games/tournament/contest/decimals` into
  ordinary `decimal(20,4)`. A contest pool is a quantity people rank by, not a
  balance we transfer, so base-unit precision buys nothing and would cost a
  special-cased column type through the whole plugin.

### Seeding is snapshotted

`games_entrant.rating` is captured at entry. Ratings move, and a bracket that
silently reshuffles because someone played elsewhere is a bug nobody will report
clearly.

### Cron

```
* * * * * php /path/to/app/scripts/Games/rounds.php
```

Only needed for judged formats — their transitions are purely on the clock,
since there are no game results to trigger them. Add a `Games/pledge` sync to
the same cadence if a contest is contract-linked.

---

## 13. The Event Engine

Two engines live in this plugin, and the split is deliberate.

|                | match                          | activity                        |
|----------------|--------------------------------|---------------------------------|
| subclass       | `Games_Engine`                 | `Games_Activity`                |
| instance       | `Games/game/{gameId}/{id}`     | `Games/round/{gameId}/{id}`     |
| shape          | turns, moves, private hands    | prompt, submissions, votes      |
| config         | `"kind": "match"`              | `"kind": "activity"`            |
| catalog        | Tier D — cards, turn-based     | Tiers A and B                   |

A caption battle is not a turn-based game where the turn is always "everyone"
and the move is always "submit". Forcing it through the match engine would make
both engines worse descriptions of what they do. Everything *around* the two —
events, check-in, groups, teams, voting, standings, the projector — is shared,
which is where the leverage actually is.

### Arrive

Two `Users_Intent` scopes, and the difference is more than duration:

- **venue** (6h) — printed at the door, redeemed by everyone. **Never completed.**
  `complete()` closes an intent; completing this one would let the first arrival
  lock out the room.
- **person** (5m) — phone to phone, redeemed once. **Completed on redemption**,
  which is what pushes to the scanned person's session over socket. That push is
  the mutual-interest reveal: both screens light up at once.

Short by default on the person scope, because a long-lived personal code gets
screenshotted and passed around, and the entire value of a person scan is that
it's evidence two people stood next to each other.

### The scan graph

`games_scan` is an edge list, one row per ordered pair. Direction is kept, not
collapsed — interest bingo and find-the-connector both care who initiated.
`Streams_RelatedTo` could hold this, but "everyone A has met" would be a relation
walk per lookup, and by the end of the night the room is dense.

Shared interests are **snapshotted at scan time**. Interests change; "you both
liked X" should stay true about that evening.

### Group vs team

Kept separate, and the plan is right to insist:

- **group** — who is standing in this huddle. Formed by scanning, lasts one round.
- **team** — a persistent competitive unit, joined deliberately.

Collapsing them makes round two of a speed-networking event inexpressible.

`Games_Group::form()` takes the **connected component** of the scan graph, not
only the people you personally scanned. In a huddle of six, one phone gets passed
around and everyone ends up connected without everyone scanning everyone —
requiring a complete graph would produce groups of two. Capped at
`Games/group/maxSize`, because by midnight the whole room is one component.

`reshuffle()` is greedy: place each person in a group where they know nobody,
and if every open group has someone they've met, place them anyway. Optimal
novelty partitioning is set-cover, and this runs between two rounds with people
standing around waiting.

### Round phases

```
waiting → grouping → submitting → voting → over
```

The organizer drives them through `Games/play`. Timed auto-advance is a config
option on top, not a replacement: in a loud room the person with the microphone
is the actual clock, and a round that closes while six people are still arguing
about a caption is worse than one that runs long.

### What the projector sees, and when

During `submitting`, `Games/round/submitted` carries **who submitted, never
what**. Showing entries as they land makes late submitters read the early ones
and converge on the same joke. `Games_Submission::exportArray()` enforces this —
content comes back null unless the round is revealed or you're the author, and
the two-truths answer key never leaves the server until the round closes.

Live vote ticks are ephemerals. **PHP cannot send one**: the node server
registers `Streams/Stream/*`, `Streams/Message/*` and `Users/emitToUser`, and
ephemerals travel client→observers by design. So the voting client emits
`Games/round/tick` itself after `Games/vote` returns, using the counts in the
response. If its socket is down the vote still counts and the projector picks it
up on the next refresh, which is the right failure mode for a number on a wall.

`voteCount` is denormalized onto `games_submission` because the projector
re-reads the ranking every second and joining `users_total` per entry to render
a top ten is the wrong shape. `users_total` stays the source of truth; the
column is a cache with one writer.

### The event page card

`Games/host` is a tool that a host app places on its own page, with `publisherId` and `hostStreamName`. Calendars does it in `Calendars/event`, when `Q.Tool.defined('Games/host')` is true, so an app without the plugin shows nothing and needs no check of its own. The tool reads `Games/host` state (`Games_Round::hostState()`) and draws:

- the open round, as a `Games/round` tool, which draws the phase and the game's own tool (`Games/caption`, `Games/duel`, `Games/twoTruths`, `Games/bingo`);
- when no round is open, the newest round for `Games.host.resultsMinutes` minutes after it closed (30 by default), so players see the result;
- the earlier rounds, as many as the option `pastShown` (3) allows, with links to the round, standings and the event's Games page;
- under the round, the controls for opening another, when the viewer manages the host stream.

A change of phase fires the DOM event `Games_round_phase` and the card reads its state at once. Otherwise it polls every `pollMs` (8000), since the test app has no socket server. It keeps the round tool's element when only what surrounds it changes; rebuilding it loses what a player has typed.

### Writing a Tier A game

Three methods. That's the whole reason the catalog's first four games are cheap:

```php
class Games_Activity_CaptionBattle extends Games_Activity
{
    function prompt($roundStream, $eventStream) { ... }   // what the round shows
    function validate($content, $roundStream, $id) { ... } // what an entry must be
    // score() defaults to vote count; override only if being right beats being liked
}
```

`prompt()` is called **once** when the round opens and stored on the stream, not
per viewer. A prompt that differs between two people looking at the same
projector is a bug that's easy to write by generating it per request.

`canVote()` defaults to forbidding votes for your own entry — for a group entry,
that means everyone in the group. Without it the largest group wins, and the game
is a headcount.

### Bingo squares are read, not claimed

`Games_Activity_InterestBingo::filled()` derives squares from `games_scan`. A
client-side claim would be trivially forged, and the squares being evidence is
the entire game.

### Open questions, answered

1. **Who publishes an event?** The community, with the organizer granted
   `adminLevel` on the event stream. An organizer-as-publisher ties the event to
   an account that can be deleted, makes a co-organizer awkward, and orphans the
   projector URL. `Places/nearby` relations are per-community anyway. This is
   what the config assumes.
2. **Group or individual caption?** `Games/submit` takes `asGroup`, and
   `allowsResubmit()` is per-game, so both run at one party without a branch.
3. **Voting pool scope.** Event-scoped, because `games_submission` is keyed by
   round. Global needs a seeding answer first, and the plan is right that it's
   much harder to seed.
4. **Prize.** Not a code question. `Assets_Credits::grant` and
   `Assets_Earned::badge` are wired in `Games/play`; what they're worth is a
   partner conversation.
5. **AR/XR.** Nothing here commits either way. The composite pipeline is Tier C
   and untouched.

---

## 14. Prior Art to Absorb

`Media/web/js/tools/games/` has quickdraw (92 lines), teams (418), and whiteboard
(1228), plus `Media/games/post.php` which hardcodes `['quickdraw', 'othergame']`
and creates a `Media/games/{name}` stream. The whiteboard is worth keeping as the
canvas layer for a real-time sub-plugin; the teams tool is a starting point for
`Games/teams`. The handler goes away.
