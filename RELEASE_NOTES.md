# Games release notes

## After 5.0 (screens and tools)

The tools and pages that 5.0 named in its config but did not have. The version stays 5.0, because there is no schema change. Tested in a browser against a Calendars event on MariaDB: a caption battle from opening to results, two truths, a duel on a phone, interest bingo with scans, a tournament from entry to bracket, consent, and the lobby and a table. Eighty-three checks pass.

### Added

- Tools `Games/round`, `Games/host`, `Games/caption`, `Games/duel`, `Games/twoTruths`, `Games/bingo`, `Games/scan` and `Games/lobby`, with their CSS under `web/css/tools/`.
- `Games/host` is the card on a Calendars event page. It shows the open round, or the newest round for `Games.host.resultsMinutes` minutes (30 by default) after it closes, so a player sees the winner instead of an empty card. Rounds before that are listed up to its option `pastShown` (3). An organizer sees the controls for opening a round under it.
- Pages with content handlers and views: round, game, event, standings, bracket, tournaments, tournament, scan, consent and lobby. Page scripts are in `web/js/Games/` and read their values from `Q.Games.*` script data.
- `Games::url($action, $fields)`, `Games::text($keys, $default)` and `Games::textPlain($keys, $default)`. `Q::text()` only interpolates and escapes; it does not look up text. `Q_Uri::url()` needs a URI array or a `"Module/action field=value"` string, not a path.
- Interest bingo has phases, a `clientState`, scoring, and a card whose squares keep their order from one request to the next.
- `Games_Round::hostState()`, which the card reads.

### Fixed

- `web/js/Games.js` registers the plugin as `Q.plugins.Games`. Without it the `{{Games}}` placeholder in tool and script URLs did not expand, and the card never loaded its files.
- Two truths: the answer key was in the slots of the projector and of players while voting was open. `Games_Submission::exportArray()` now leaves the lie out unless it is passed the option `answers`, which only a finished round does.
- `Streams::related()` takes the relation type in `$options['type']`, not as a fourth argument. `Games_Event::interests()`, `Games_Lobby`, `Games_Activity_CaptionBattle` and `Games_Photo` passed it the other way and failed with a type error.
- The lobby page ignored its `gameId` route field, so every lobby URL showed the picker. Tables are listed from each publisher's own relations, because players publish their tables and `Streams::related()` returns only streams of the category's publisher.
- `Games/lobby` streams default to write level 23 (relate). At 10 a player could not open a table and got "not authorized".
- A withdrawn tournament entry no longer counts toward `entrantsMax`, is no longer seeded into the bracket and is no longer placed. `Games_Tournament::entrants()` leaves withdrawn rows out unless given a status.
- A group size typed by the organizer is kept when the card redraws.
- Pages printed `Games/content` where a label belonged, because they called `Q::text()` as if it looked text up.

### Not changed

- Team tournaments have no team picker on the entry page.
- The consent and photo flow was not run with the AI plugin.
- Match-engine boards were tried only with a stub table.
- `Users_Quota` needs MySQL, so Games runs on MySQL or MariaDB and not in the SQLite Calendars app.
- There is no socket server in the test app; the tools poll.

## 5.0 (integration fixes)

Found by running the plugin against Calendars events, through the real HTTP handlers, with a person logged in for each role. Seventy-one checks across a caption battle round, a four-person bracket and door check-in all pass on MySQL.

### Installing

- `config/plugin.json` said version 1.0 while the schema scripts go up to 5.0. The installer runs only scripts at or below the plugin version, so the tables added in 2.0, 3.0 and 5.0 were never created. The version is now 5.0.
- `scripts/Games/5.0-Games.sqlite` is new. Without it a SQLite app got no Games tables, because the installer does not run `.mysql` scripts on SQLite.
- `web/Games.js` moved to `web/js/Games.js`, and `handlers/Games/before/Q_responseExtras.php` adds it to the page. Before this the Games tools were never loaded.

### Streams

- `Games/round/{gameId}`, `Games/game/{gameId}` and `Games/tournament/{gameId}` were created with read, write and admin levels of 0, because Streams reads the config defaults of the exact type only. `Games::levels()` now supplies the levels declared for the base type at each place a stream is created. Without it, entrants could not join a bracket.
- `Games_Tournament_Round` is now `Games_TournamentRound`, the name the model generator produces. The old name had no base class, so starting a tournament failed with a missing class.
- `Games_Tournament::openRound()` no longer reads `judgingTime` and `revokeTime` on rounds that are not judged.

### Handlers

- `Games/submit` and `Games/photo` passed the quota arguments in the wrong order, and never called `used()`, so the transaction `Users_Quota::check()` opens rolled back every write. Both are fixed.
- `Games/submit` now records `entrantCount` and `prizeClass`. Every group had been scored as a solo entry.
- `Games/submit` re-reads the saved row, so the response has `voteCount`, `score` and the other defaulted fields.
- `Games/play` no longer reads `points` on a standing row that does not exist yet.
- `Games/screen` rebuilds the round's stream name from the route's round id. The route carries no stream name, so the projector returned 400.
- `Games/checkin` no longer requires the Metrics plugin.
- `Q::normalize()` does not exist; the calls are now `Q_Utils::normalize()`.

### Check-in codes

- `Games_Event::venueIntent()` and `personIntent()` called `Users_Intent::newIntent()` with the arguments out of order, and the `Games/checkin` and `Games/scan` actions were not registered under `Users/intents/actions`. Both are fixed.
- `Games/intent` is a new POST handler that mints a venue code for a manager or a person code for an attendee. `Users_Intent::newIntent()` needs a request with a session, so nothing else could produce a code.

### Added

- The event `Games/checkin/join`, fired by `Games_Event::checkin()` before it joins the scanner to the host stream. A handler under `Q/handlersAfterEvent` sets `$result` to false to skip the join, and the arrival is recorded either way.

### Not changed

- `Games/play` and `Games/tournament` require manage level on the host stream. A Calendars event gives it to the labels in `Calendars/events/staffAccess` (staff, organizers and matchmakers by default) when it is created, through `Calendars_Event::grantStaffAccess()`. On another kind of host the app has to give it.
- `Games/checkin` still joins the scanner to the host stream unless a handler of `Games/checkin/join` says not to. Without one, on a Calendars event it adds an unbooked person to the participants.
- The tools and pages that the config named but the plugin lacked are in the section above.
