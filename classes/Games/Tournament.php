<?php
/**
 * @module Games
 */
/**
 * A tournament. The row lives in games_tournament; the identity is the stream
 * it belongs to, which carries title, access, chat and participants.
 *
 * This class runs the round loop that every format shares: open a round, pair
 * it, create the game streams, collect results, resolve advancement, settle
 * prizes, and either open the next round or finish. Formats supply only the
 * pairing and the advancement decision.
 *
 * @class Games_Tournament
 * @extends Base_Games_Tournament
 */
class Games_Tournament extends Base_Games_Tournament
{
	function setUp()
	{
		parent::setUp();
	}

	/**
	 * @method getAllExtras
	 * @return {array}
	 */
	function getAllExtras()
	{
		return empty($this->extra) ? array() : json_decode($this->extra, true);
	}

	/**
	 * @method setExtra
	 */
	function setExtra($name, $value = null)
	{
		$extra = $this->getAllExtras();
		if (is_array($name)) {
			foreach ($name as $k => $v) {
				$extra[$k] = $v;
			}
		} else {
			$extra[$name] = $value;
		}
		$this->extra = Q::json_encode($extra, Q::JSON_FORCE_OBJECT);
		return $this;
	}

	/**
	 * @method formatObject
	 * @return {Games_Tournament_Format}
	 */
	function formatObject()
	{
		$className = Q_Config::expect(
			'Games', 'tournament', 'formats', $this->format, 'class'
		);
		if (!class_exists($className, true)) {
			throw new Q_Exception_MissingClass(array('className' => $className));
		}
		return new $className($this);
	}

	/**
	 * @method entrants
	 * @param {string|array} [$status] filter, e.g. 'active'. Without it, every entrant except the withdrawn ones.
	 * @return {array} entrantId => Games_Entrant
	 */
	function entrants($status = null)
	{
		$criteria = array(
			'publisherId' => $this->publisherId,
			'streamName' => $this->streamName
		);
		if ($status) {
			$criteria['status'] = $status;
		}
		$rows = Games_Entrant::select('*')
			->where($criteria)
			->fetchDbRows(null, '', 'entrantId');
		if (!$status) {
			// A withdrawn entry keeps its row so that it can be reversed, but it is not an entrant:
			// it takes no seat in a bracket, no place in the count and no placement.
			foreach ($rows as $id => $row) {
				if ($row->status === 'withdrawn') {
					unset($rows[$id]);
				}
			}
		}
		return $rows;
	}

	/**
	 * Every pairing so far, for rematch avoidance and tiebreak computation.
	 * @method history
	 * @return {array}
	 */
	function history()
	{
		return Games_Pairing::select('*')->where(array(
			'publisherId' => $this->publisherId,
			'streamName' => $this->streamName
		))->orderBy('ordinal')->fetchDbRows();
	}

	/**
	 * Begin the tournament: seed the field, close entry, open round 1.
	 * @method start
	 * @param {string} $asUserId
	 * @return {Games_TournamentRound}
	 */
	function start($asUserId)
	{
		if ($this->state !== 'open') {
			throw new Games_Exception_WrongPhase(array('phase' => $this->state));
		}
		$entrants = $this->entrants();
		if (count($entrants) < 2) {
			throw new Games_Exception_NotEnoughPlayers(array(
				'min' => 2, 'count' => count($entrants)
			));
		}

		// Seed from ratings, snapshotting each entrant's rating so that
		// reseeding later reproduces the same bracket. Ratings move; a bracket
		// that silently reshuffles because someone played elsewhere is a bug
		// people will not report clearly.
		$this->seed();
		$entrants = $this->entrants();

		$format = $this->formatObject();
		$this->roundCount = $this->roundCount ?: $format->roundCount(count($entrants));
		$this->state = 'running';
		$this->startedTime = time();
		$this->currentRound = 0;
		$this->save();

		Games_Entrant::update()
			->set(array('status' => 'active'))
			->where(array(
				'publisherId' => $this->publisherId,
				'streamName' => $this->streamName,
				'status' => 'entered'
			))->execute();

		return $this->openRound($asUserId, 1);
	}

	/**
	 * Assign seeds by rating, highest first. Entrants with an explicit seed keep it.
	 * @method seed
	 */
	function seed()
	{
		$entrants = $this->entrants();
		$default = (float)Q_Config::get('Games', 'balance', 'defaultRating', 1500);
		$unseeded = array();
		$taken = array();
		foreach ($entrants as $entrant) {
			if ((int)$entrant->seed) {
				$taken[(int)$entrant->seed] = true;
			} else {
				$unseeded[] = $entrant;
			}
		}
		if ($this->gameId) {
			$ids = array();
			foreach ($unseeded as $entrant) {
				$ids[] = $entrant->entrantId;
			}
			$ratings = array();
			if ($ids) {
				$rows = Games_Rating::select('*')->where(array(
					'userId' => $ids, 'gameId' => $this->gameId
				))->fetchDbRows();
				foreach ($rows as $row) {
					$ratings[$row->userId] = (float)$row->rating;
				}
			}
			foreach ($unseeded as $entrant) {
				$entrant->rating = Q::ifset($ratings, $entrant->entrantId, $default);
			}
		}
		usort($unseeded, function ($a, $b) {
			return $a->rating < $b->rating ? 1 : ($a->rating > $b->rating ? -1 : 0);
		});
		$next = 1;
		foreach ($unseeded as $entrant) {
			while (!empty($taken[$next])) {
				++$next;
			}
			$entrant->seed = $next++;
			$entrant->save();
		}
	}

	/**
	 * Pair a round and create its games.
	 * @method openRound
	 * @param {string} $asUserId
	 * @param {integer} $ordinal
	 * @return {Games_TournamentRound}
	 */
	function openRound($asUserId, $ordinal)
	{
		$format = $this->formatObject();
		$entrants = $this->entrants('active');
		$history = $this->history();
		$pairings = $format->pair($entrants, $ordinal, $history);

		$round = new Games_TournamentRound();
		$round->publisherId = $this->publisherId;
		$round->streamName = $this->streamName;
		$round->ordinal = $ordinal;
		$round->title = $this->roundTitle($ordinal, count($entrants));
		$round->state = $format->isJudged() ? 'entering' : 'playing';
		$round->startTime = time();

		$windows = Q::ifset($this->getAllExtras(), 'windows', array());
		if ($format->isJudged()) {
			// The ContestContract stage lifecycle: work, then judging, then a
			// window for pledgers to revoke, then settlement.
			$play = (int)Q::ifset($windows, 'playing', 604800);
			$judge = (int)Q::ifset($windows, 'judging', 259200);
			$revoke = (int)Q::ifset($windows, 'revoking', 86400);
			$round->judgingTime = time() + $play;
			$round->revokeTime = $round->judgingTime + $judge;
			$round->endTime = $round->revokeTime + $revoke;
		}
		$round->save(true);

		foreach ($pairings as $slot => $p) {
			$pairing = new Games_Pairing();
			$pairing->publisherId = $this->publisherId;
			$pairing->streamName = $this->streamName;
			$pairing->ordinal = $ordinal;
			$pairing->slot = $slot;
			$pairing->bracket = Q::ifset($p, 'bracket', '');
			$pairing->entrantA = $p['entrantA'];
			$pairing->entrantB = Q::ifset($p, 'entrantB', '');
			if (!$pairing->entrantB) {
				// A bye needs no game and no waiting.
				$pairing->result = 'bye';
				$pairing->reportedTime = time();
			}
			$pairing->save(true);

			if ($pairing->entrantB and $this->gameId) {
				$this->createGameFor($asUserId, $pairing);
			}
		}

		$this->currentRound = $ordinal;
		$this->save();

		$stream = Streams::fetchOne($asUserId, $this->publisherId, $this->streamName, true);
		$stream->post($asUserId, array(
			'type' => 'Games/tournament/round',
			'content' => $round->title,
			'instructions' => Q::json_encode(array(
				'ordinal' => $ordinal,
				'state' => $round->state,
				'pairings' => count($pairings),
				'judgingTime' => Q::ifset($round->fields, 'judgingTime', null),
				'revokeTime' => Q::ifset($round->fields, 'revokeTime', null)
			))
		), true);

		// A round of nothing but byes resolves immediately rather than waiting
		// for results that will never arrive.
		if ($this->gameId and $this->pendingCount($ordinal) === 0) {
			$this->closeRound($asUserId, $ordinal);
			$round->retrieve();
		}

		return $round;
	}

	/**
	 * Create the game stream for a pairing and seat both entrants.
	 * @method createGameFor
	 * @return {Streams_Stream}
	 */
	function createGameFor($asUserId, $pairing)
	{
		// A bracket does not care which engine settles a pairing. If the game is
		// an activity — a caption battle, a trivia set — the pairing opens a
		// Games/round and the two entrants compete inside it; if it is a match,
		// it opens a Games/game with turns. Without this, tournaments only ever
		// worked for chess-shaped games, which is most of the catalog excluded.
		$kind = Q_Config::get('Games', 'games', $this->gameId, 'kind', 'match');
		if ($kind === 'activity') {
			return $this->createRoundFor($asUserId, $pairing);
		}
		$type = "Games/game/{$this->gameId}";
		$stream = Streams::create($asUserId, $this->publisherId, $type, Games::levels('Games/game') + array(
			'title' => $this->roundTitle($pairing->ordinal, 0)
				. ' — ' . Streams::displayName($pairing->entrantA)
				. ' vs ' . Streams::displayName($pairing->entrantB),
			'attributes' => Q::json_encode(array(
				'gameId' => $this->gameId,
				'phase' => 'waiting',
				'turn' => '',
				'moveCount' => 0,
				'state' => array(),
				'teams' => array(),
				'wager' => 0,
				'host' => $asUserId,
				// The back-reference the result hook follows.
				'tournament' => array(
					'publisherId' => $this->publisherId,
					'streamName' => $this->streamName,
					'ordinal' => (int)$pairing->ordinal,
					'slot' => (int)$pairing->slot
				)
			))
		), array(
			'relate' => array(
				'publisherId' => $this->publisherId,
				'streamName' => $this->streamName,
				'type' => 'Games/tournament/game',
				'weight' => (int)$pairing->ordinal * 1000 + (int)$pairing->slot
			),
			'skipAccess' => true
		));

		foreach ($this->membersOf($pairing->entrantA) as $userId) {
			$stream->join(array('userId' => $userId, 'subscribed' => true));
		}
		foreach ($this->membersOf($pairing->entrantB) as $userId) {
			$stream->join(array('userId' => $userId, 'subscribed' => true));
		}

		$pairing->gamePublisherId = $stream->publisherId;
		$pairing->gameStreamName = $stream->name;
		$pairing->save();

		return $stream;
	}

	/**
	 * Open an activity round for a pairing.
	 *
	 * The round's host is the tournament stream, so everything the event engine
	 * already does — phases, submissions, voting, the projector — works inside a
	 * bracket without knowing it is in one. The round reports back through the
	 * same Games/game/ended hook path via Games/round/closed.
	 *
	 * @method createRoundFor
	 * @param {string} $asUserId
	 * @param {Games_Pairing} $pairing
	 * @return {Streams_Stream}
	 */
	function createRoundFor($asUserId, $pairing)
	{
		$activity = Games_Activity::forGame($this->gameId);
		$type = "Games/round/{$this->gameId}";

		$stream = Streams::create($asUserId, $this->publisherId, $type, Games::levels('Games/round') + array(
			'title' => $this->roundTitle($pairing->ordinal, 0),
			'attributes' => Q::json_encode(array(
				'gameId' => $this->gameId,
				'hostStreamName' => $this->streamName,
				'phase' => 'waiting',
				'promptIndex' => (int)$pairing->ordinal,
				'openedTime' => time(),
				// The back-reference the result hook follows, identical in shape
				// to the one a match game carries.
				'tournament' => array(
					'publisherId' => $this->publisherId,
					'streamName' => $this->streamName,
					'ordinal' => (int)$pairing->ordinal,
					'slot' => (int)$pairing->slot
				)
			))
		), array(
			'relate' => array(
				'publisherId' => $this->publisherId,
				'streamName' => $this->streamName,
				'type' => 'Games/rounds',
				'weight' => (int)$pairing->ordinal * 1000 + (int)$pairing->slot
			),
			'skipAccess' => true
		));

		$hostStream = Streams::fetchOne(
			$asUserId, $this->publisherId, $this->streamName, true
		);
		$stream->setAttribute('prompt', $activity->prompt($stream, $hostStream));
		$stream->save();

		foreach ($this->membersOf($pairing->entrantA) as $userId) {
			$stream->join(array('userId' => $userId, 'subscribed' => true));
		}
		foreach ($this->membersOf($pairing->entrantB) as $userId) {
			$stream->join(array('userId' => $userId, 'subscribed' => true));
		}

		$pairing->gamePublisherId = $stream->publisherId;
		$pairing->gameStreamName = $stream->name;
		$pairing->save();

		return $stream;
	}

	/**
	 * The userIds behind an entrant. For a user tournament that's the entrant;
	 * for a team tournament it's the roster.
	 * @method membersOf
	 * @return {array}
	 */
	function membersOf($entrantId)
	{
		if (!$entrantId) {
			return array();
		}
		if ($this->entrantType === 'user') {
			return array($entrantId);
		}
		$entrant = new Games_Entrant();
		$entrant->publisherId = $this->publisherId;
		$entrant->streamName = $this->streamName;
		$entrant->entrantId = $entrantId;
		if (!$entrant->retrieve()) {
			return array();
		}
		$members = json_decode($entrant->members, true);
		return is_array($members) ? $members : array();
	}

	/**
	 * How many pairings in a round are still waiting on a result.
	 * @method pendingCount
	 * @return {integer}
	 */
	function pendingCount($ordinal)
	{
		$rows = Games_Pairing::select('COUNT(1)')->where(array(
			'publisherId' => $this->publisherId,
			'streamName' => $this->streamName,
			'ordinal' => $ordinal,
			'result' => 'pending'
		))->execute()->fetchAll(PDO::FETCH_COLUMN, 0);
		return (int)Q::ifset($rows, 0, 0);
	}

	/**
	 * Record the outcome of a finished game against its pairing, and close the
	 * round if that was the last one outstanding.
	 *
	 * Called from the Games/game/ended hook, so a tournament game reporting
	 * itself is the same code path as a director entering a result by hand.
	 *
	 * @method reportResult
	 * @static
	 * @param {Streams_Stream} $gameStream
	 * @param {array} $ended the instructions from the Games/game/ended message
	 * @return {boolean} whether a pairing was updated
	 */
	static function reportResult($gameStream, array $ended)
	{
		$ref = $gameStream->getAttribute('tournament', null);
		if (!$ref) {
			return false; // a casual game, not part of anything
		}
		$pairing = new Games_Pairing();
		$pairing->publisherId = $ref['publisherId'];
		$pairing->streamName = $ref['streamName'];
		$pairing->ordinal = $ref['ordinal'];
		$pairing->slot = $ref['slot'];
		if (!$pairing->retrieve() or $pairing->result !== 'pending') {
			return false; // already reported; do not overwrite
		}

		$tournament = new Games_Tournament();
		$tournament->publisherId = $ref['publisherId'];
		$tournament->streamName = $ref['streamName'];
		if (!$tournament->retrieve()) {
			return false;
		}

		$winners = Q::ifset($ended, 'winners', array());
		$outcome = Q::ifset($ended, 'outcome', 'win');

		if ($outcome === 'draw') {
			$pairing->result = 'draw';
			$pairing->scoreA = $pairing->scoreB = 0.5;
		} else {
			$aWon = self::entrantWon($tournament, $pairing->entrantA, $winners);
			$bWon = self::entrantWon($tournament, $pairing->entrantB, $winners);
			if ($aWon and !$bWon) {
				$pairing->result = $outcome === 'timeout' ? 'forfeitB' : 'a';
				$pairing->scoreA = 1; $pairing->scoreB = 0;
			} else if ($bWon and !$aWon) {
				$pairing->result = $outcome === 'timeout' ? 'forfeitA' : 'b';
				$pairing->scoreA = 0; $pairing->scoreB = 1;
			} else {
				$pairing->result = 'doubleForfeit';
			}
		}
		$pairing->reportedTime = time();
		$pairing->save();

		if ($tournament->pendingCount($pairing->ordinal) === 0) {
			$tournament->closeRound(
				$gameStream->publisherId, $pairing->ordinal
			);
		}
		return true;
	}

	/**
	 * Whether an entrant is among the winners of a game. For a team entrant the
	 * winner may be reported as any of its members or as a team key.
	 * @method entrantWon
	 * @static
	 * @return {boolean}
	 */
	static function entrantWon($tournament, $entrantId, array $winners)
	{
		if (!$entrantId) {
			return false;
		}
		if (in_array($entrantId, $winners, true)) {
			return true;
		}
		foreach ($tournament->membersOf($entrantId) as $userId) {
			if (in_array($userId, $winners, true)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolve a round: apply scores, advance and eliminate, then open the next
	 * round or settle the tournament.
	 * @method closeRound
	 * @param {string} $asUserId
	 * @param {integer} $ordinal
	 * @return {Games_TournamentRound}
	 */
	function closeRound($asUserId, $ordinal)
	{
		$round = new Games_TournamentRound();
		$round->publisherId = $this->publisherId;
		$round->streamName = $this->streamName;
		$round->ordinal = $ordinal;
		if (!$round->retrieve()) {
			throw new Q_Exception_MissingRow(array(
				'table' => 'round', 'criteria' => "ordinal $ordinal"
			));
		}
		if (in_array($round->state, array('settled', 'cancelled'), true)) {
			return $round; // idempotent — the cron and a live report can race
		}

		$format = $this->formatObject();
		$entrants = $this->entrants('active');
		$pairings = Games_Pairing::select('*')->where(array(
			'publisherId' => $this->publisherId,
			'streamName' => $this->streamName,
			'ordinal' => $ordinal
		))->orderBy('slot')->fetchDbRows();

		$r = $format->resolve($entrants, $pairings, $round);

		foreach (Q::ifset($r, 'scores', array()) as $entrantId => $points) {
			if (!isset($entrants[$entrantId])) {
				continue;
			}
			$entrant = $entrants[$entrantId];
			$entrant->score = (float)$entrant->score + (float)$points;
			if (isset($r['tiebreaks'][$entrantId])) {
				$entrant->tiebreak = (float)$r['tiebreaks'][$entrantId];
			}
			if (isset($r['losses'][$entrantId])) {
				$entrant->losses = (int)$r['losses'][$entrantId];
			}
			$entrant->save();
		}
		foreach (Q::ifset($r, 'eliminate', array()) as $entrantId) {
			if (!isset($entrants[$entrantId])) {
				continue;
			}
			$entrants[$entrantId]->status = 'eliminated';
			$entrants[$entrantId]->eliminatedRound = $ordinal;
			$entrants[$entrantId]->save();
		}

		$round->state = 'settled';
		$round->endTime = time();
		$round->save();

		$stream = Streams::fetchOne($asUserId, $this->publisherId, $this->streamName, true);
		$stream->post($asUserId, array(
			'type' => 'Games/tournament/round',
			'content' => $round->title . ' complete',
			'instructions' => Q::json_encode(array(
				'ordinal' => $ordinal,
				'state' => 'settled',
				'advanced' => Q::ifset($r, 'advance', array()),
				'eliminated' => Q::ifset($r, 'eliminate', array())
			))
		), true);

		if (!empty($r['over'])) {
			$this->settle($asUserId, $format);
		} else {
			$this->openRound($asUserId, $ordinal + 1);
		}
		return $round;
	}

	/**
	 * Final placements and prizes.
	 * @method settle
	 */
	function settle($asUserId, $format = null)
	{
		$format = $format ?: $this->formatObject();
		$all = $this->entrants();
		$placements = $format->placements($all);

		$prizes = Q::ifset($this->getAllExtras(), 'prizes', array());
		$communityId = Users::communityId();
		// Whether there is a pledge pool decides where prize money comes from.
		$pool = 0;
		foreach (Games_Pledge::select('amount')->where(array(
			'publisherId' => $this->publisherId,
			'streamName' => $this->streamName,
			'state' => array('pledged', 'delegated')
		))->fetchAll(PDO::FETCH_COLUMN, 0) as $a) {
			$pool += (float)$a;
		}

		foreach ($placements as $entrantId => $place) {
			if (!isset($all[$entrantId])) {
				continue;
			}
			$entrant = $all[$entrantId];
			$entrant->placement = $place;
			$entrant->status = 'placed';
			$prize = (float)Q::ifset($prizes, (string)$place, 0);
			$entrant->prize = $prize;
			$entrant->save();

			if ($prize > 0) {
				// Split a team prize evenly. Anything cleverer is the
				// organizer's business, not this plugin's.
				$members = $this->membersOf($entrantId);
				if ($members) {
					// Floor the split and give the remainder to the first member,
					// rather than losing it to rounding.
					$each = floor($prize / count($members));
					$remainder = $prize - ($each * count($members));
					foreach ($members as $i => $userId) {
						$share = $each + ($i === 0 ? $remainder : 0);
						if ($share <= 0) {
							continue;
						}
						// If the contest had a pledge pool, prizes come out of
						// it. grant() is right only for a prize the community is
						// funding itself, which is a different decision and
						// belongs in config, not implied by the code path.
						if ($pool > 0) {
							Assets_Credits::transfer(
								$communityId, $share, 'Games/prize', $userId, $communityId,
								array(
									'fromPublisherId' => $this->publisherId,
									'fromStreamName' => $this->streamName
								)
							);
						} else {
							Assets_Credits::grant(
								$communityId, $share, 'Games/prize', $userId
							);
						}
					}
				}
			}
		}

		$this->state = 'settled';
		$this->endedTime = time();
		$this->save();

		$stream = Streams::fetchOne($asUserId, $this->publisherId, $this->streamName, true);
		$stream->post($asUserId, array(
			'type' => 'Games/tournament/ended',
			'content' => '',
			'instructions' => Q::json_encode(array('placements' => $placements))
		), true);
	}

	/**
	 * Human-readable round name. Elimination rounds get the names people use.
	 * @method roundTitle
	 * @return {string}
	 */
	function roundTitle($ordinal, $activeCount)
	{
		$total = (int)$this->roundCount;
		if ($total and in_array($this->format, array('singleElimination'), true)) {
			$fromEnd = $total - (int)$ordinal;
			if ($fromEnd === 0) { return 'Final'; }
			if ($fromEnd === 1) { return 'Semifinals'; }
			if ($fromEnd === 2) { return 'Quarterfinals'; }
		}
		if ($this->format === 'judged') {
			return "Stage $ordinal";
		}
		return "Round $ordinal";
	}

	/**
	 * Winner of a pairing, or empty if it's undecided or a double forfeit.
	 * @method winnerOf
	 * @static
	 * @return {string}
	 */
	static function winnerOf($pairing)
	{
		switch ($pairing->result) {
			case 'a': case 'forfeitB': return $pairing->entrantA;
			case 'b': case 'forfeitA': return $pairing->entrantB;
			case 'bye': return $pairing->entrantA;
			default: return '';
		}
	}

	/**
	 * Loser of a pairing, or empty. A bye has no loser.
	 * @method loserOf
	 * @static
	 * @return {string}
	 */
	static function loserOf($pairing)
	{
		switch ($pairing->result) {
			case 'a': case 'forfeitB': return $pairing->entrantB;
			case 'b': case 'forfeitA': return $pairing->entrantA;
			default: return '';
		}
	}

	/**
	 * The forId used for judge votes, so Users_Total aggregates per entrant
	 * per round rather than across the whole contest.
	 * @method voteId
	 * @static
	 * @return {string}
	 */
	static function voteId($publisherId, $streamName, $ordinal, $entrantId)
	{
		return implode("\t", array($publisherId, $streamName, $ordinal, $entrantId));
	}

	/**
	 * @method __set_state
	 * @static
	 */
	static function __set_state(array $array)
	{
		$result = new Games_Tournament();
		foreach ($array as $k => $v) {
			$result->$k = $v;
		}
		return $result;
	}
};
