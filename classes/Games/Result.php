<?php
/**
 * @module Games
 */
/**
 * Class representing 'Result' rows in the 'Games' database.
 * @class Games_Result
 * @extends Base_Games_Result
 */
class Games_Result extends Base_Games_Result
{
	/**
	 * @method setUp
	 */
	function setUp()
	{
		parent::setUp();
	}

	/**
	 * Write the finished-match records and update ratings.
	 * Called from Games/move/post.php inside the move transaction, so a game
	 * that ends and a result that doesn't exist can't come apart.
	 *
	 * Writes three things:
	 *  - games_result, indexed by (gameId, endedTime) for "recent games"
	 *  - games_played, one row per player, indexed by (userId, gameId, endedTime)
	 *    for "my games". Scanning streams to answer that is not affordable.
	 *  - games_rating, via Games_Rating::apply()
	 *
	 * @method record
	 * @static
	 * @param {Streams_Stream} $stream
	 * @param {string} $gameId
	 * @param {array} $r the engine's return value from apply() or timeout()
	 * @return {Games_Result}
	 */
	static function record($stream, $gameId, array $r)
	{
		$publisherId = $stream->publisherId;
		$streamName = $stream->name;
		$outcome = Q::ifset($r, 'outcome', 'win');
		$winners = Q::ifset($r, 'winners', array());
		$teams = $stream->getAttribute('teams', array());

		$result = new Games_Result();
		$result->publisherId = $publisherId;
		$result->streamName = $streamName;
		$result->gameId = $gameId;
		$result->startedTime = $stream->getAttribute('startedTime', null);
		$result->endedTime = time();
		$result->outcome = $outcome;
		$result->winners = Q::json_encode(array_values($winners));
		$result->moveCount = (int)$stream->getAttribute('moveCount', 0);
		$result->save(true);

		$participants = Streams_Participant::select('*')->where(array(
			'publisherId' => $publisherId,
			'streamName' => $streamName,
			'state' => 'participating'
		))->fetchDbRows();

		$rows = array();
		$scores = array();
		foreach ($participants as $p) {
			$team = Games::team($p);
			$won = in_array($p->userId, $winners, true)
				|| ($team && in_array($team, $winners, true));
			if ($outcome === 'draw') {
				$playerOutcome = 'drew';
				$score = 0.5;
			} else if ($outcome === 'abandoned') {
				$playerOutcome = 'abandoned';
				$score = null; // unrated
			} else {
				$playerOutcome = $won ? 'won' : 'lost';
				$score = $won ? 1.0 : 0.0;
			}
			$rows[] = array(
				'userId' => $p->userId,
				'publisherId' => $publisherId,
				'streamName' => $streamName,
				'gameId' => $gameId,
				'team' => $team,
				'outcome' => $playerOutcome,
				'ratingDelta' => 0,
				'endedTime' => $result->endedTime
			);
			if (isset($score)) {
				$scores[$p->userId] = $score;
			}
		}
		if ($rows) {
			Games_Played::insertManyAndExecute($rows, array(
				'onDuplicateKeyUpdate' => array(
					'outcome' => new Db_Expression('VALUES(outcome)'),
					'endedTime' => new Db_Expression('VALUES(endedTime)')
				)
			));
		}
		if ($scores and count($scores) > 1) {
			$deltas = Games_Rating::apply($gameId, $scores);
			foreach ($deltas as $userId => $delta) {
				Games_Played::update()
					->set(array('ratingDelta' => $delta))
					->where(compact('userId', 'publisherId', 'streamName'))
					->execute();
			}
		}
		return $result;
	}

	/**
	 * @method __set_state
	 * @static
	 */
	static function __set_state(array $array)
	{
		$result = new Games_Result();
		foreach ($array as $k => $v) {
			$result->$k = $v;
		}
		return $result;
	}
};
