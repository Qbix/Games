<?php
/**
 * @module Games
 */
/**
 * Class representing 'Rating' rows in the 'Games' database — per-game skill rating.
 * @class Games_Rating
 * @extends Base_Games_Rating
 */
class Games_Rating extends Base_Games_Rating
{
	/**
	 * @method setUp
	 */
	function setUp()
	{
		parent::setUp();
	}


	/**
	 * Update ratings after a finished game.
	 *
	 * This is Elo with a K factor scaled by the player's deviation, not Glicko-2
	 * proper — new players move fast, settled ones slowly. The deviation and
	 * volatility columns exist so a real Glicko-2 implementation can drop in
	 * later without a migration.
	 *
	 * Every player is rated against the field: their score is compared to the
	 * average of everyone else's. For a two-player game that reduces to the
	 * ordinary head-to-head update; for a six-player free-for-all it gives a
	 * sensible answer without needing pairwise results the game never produced.
	 *
	 * @method apply
	 * @static
	 * @param {string} $gameId
	 * @param {array} $scores userId => 1.0 win, 0.5 draw, 0.0 loss
	 * @return {array} userId => rating delta
	 */
	static function apply($gameId, array $scores)
	{
		$userIds = array_keys($scores);
		$default = Q_Config::get('Games', 'balance', 'defaultRating', 1500);
		$rows = Games_Rating::select('*')->where(array(
			'userId' => $userIds,
			'gameId' => $gameId
		))->fetchDbRows(null, '', 'userId');

		$before = array();
		foreach ($userIds as $userId) {
			$before[$userId] = isset($rows[$userId])
				? (float)$rows[$userId]->rating
				: (float)$default;
		}

		$deltas = array();
		foreach ($userIds as $userId) {
			$others = array_diff($userIds, array($userId));
			if (!$others) {
				continue;
			}
			$opponentRating = 0.0;
			$opponentScore = 0.0;
			foreach ($others as $other) {
				$opponentRating += $before[$other];
				$opponentScore += $scores[$other];
			}
			$opponentRating /= count($others);
			$opponentScore /= count($others);

			$row = isset($rows[$userId]) ? $rows[$userId] : null;
			$rd = $row ? (float)$row->deviation : 350.0;
			$games = $row ? (int)$row->gamesCount : 0;

			// K scaled by deviation: new players move fast, settled ones slowly.
			$k = 16 + ($rd / 350.0) * 32;
			$expected = 1 / (1 + pow(10, ($opponentRating - $before[$userId]) / 400));
			$actual = $scores[$userId] > $opponentScore
				? 1.0
				: ($scores[$userId] < $opponentScore ? 0.0 : 0.5);
			$delta = $k * ($actual - $expected);

			$r = new Games_Rating();
			$r->userId = $userId;
			$r->gameId = $gameId;
			$r->rating = $before[$userId] + $delta;
			$r->deviation = max(50.0, $rd * 0.94);
			$r->volatility = $row ? $row->volatility : 0.06;
			$r->gamesCount = $games + 1;
			$r->save(true);

			$deltas[$userId] = round($delta, 4);
		}
		return $deltas;
	}

	/**
	 * Implements the __set_state method, so it can work with
	 * with var_export and be re-imported successfully.
	 * @method __set_state
	 * @static
	 * @param {array} $array
	 * @return {Games_Rating}
	 */
	static function __set_state(array $array)
	{
		$result = new Games_Rating();
		foreach ($array as $k => $v) {
			$result->$k = $v;
		}
		return $result;
	}
};
