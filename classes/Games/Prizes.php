<?php
/**
 * @module Games
 */
/**
 * Prize classes by entry size.
 *
 * A pair and a group of six are not competing at the same thing. Six people
 * agreeing on one caption is harder, funnier and took more of the evening than
 * two people agreeing, so they score in their own class for their own prize.
 *
 * The point is not fairness, it is incentive: if a bigger group wins a bigger
 * prize, the way to win is to go and meet a fourth person. That turns the
 * scoring into the same thing the event is for, which is the whole argument in
 * the deck for why games belong at a networking event at all.
 *
 * @class Games_Prizes
 * @abstract
 */
abstract class Games_Prizes
{
	/**
	 * Which class an entry of this size competes in.
	 * @method classFor
	 * @static
	 * @param {integer} $entrantCount
	 * @return {string}
	 */
	static function classFor($entrantCount)
	{
		$classes = self::classes();
		$best = '';
		foreach ($classes as $key => $class) {
			$min = (int)Q::ifset($class, 'min', 1);
			$max = (int)Q::ifset($class, 'max', 0);
			if ($entrantCount >= $min and (!$max or $entrantCount <= $max)) {
				$best = $key;
			}
		}
		// Bigger than every class: the largest one still takes them, rather than
		// a group of nine being unranked for being too successful.
		if (!$best and $classes) {
			end($classes);
			$best = key($classes);
		}
		return $best;
	}

	/**
	 * @method classes
	 * @static
	 * @return {array}
	 */
	static function classes()
	{
		return Q_Config::get('Games', 'prizeClasses', array(
			'solo' => array('min' => 1, 'max' => 1, 'title' => 'Solo', 'multiplier' => 1),
			'pair' => array('min' => 2, 'max' => 2, 'title' => 'Pair', 'multiplier' => 2),
			'trio' => array('min' => 3, 'max' => 3, 'title' => 'Trio', 'multiplier' => 3.5),
			'crew' => array('min' => 4, 'max' => 5, 'title' => 'Crew', 'multiplier' => 5),
			'ensemble' => array('min' => 6, 'max' => 0, 'title' => 'Ensemble', 'multiplier' => 8)
		));
	}

	/**
	 * Points for placing in a class.
	 *
	 * Multiplied by the class, so first place in a group of six pays more than
	 * first place in a pair. Superlinear on purpose: a fourth person is harder
	 * to recruit than a third, and the reward has to rise faster than the
	 * difficulty or nobody bothers past three.
	 *
	 * @method award
	 * @static
	 * @param {string} $prizeClass
	 * @param {integer} $rank 1-based
	 * @return {float}
	 */
	static function award($prizeClass, $rank)
	{
		$byRank = Q_Config::get('Games', 'points', 'byRank', array(5, 3, 2, 1));
		$base = (float)Q::ifset($byRank, $rank - 1, 0);
		if ($base <= 0) {
			return 0;
		}
		$classes = self::classes();
		$multiplier = (float)Q::ifset($classes, $prizeClass, 'multiplier', 1);
		return round($base * $multiplier, 4);
	}

	/**
	 * Rank submissions within each class rather than against each other.
	 * @method rank
	 * @static
	 * @param {array} $submissions already ordered by score descending
	 * @return {array} prizeClass => list of Games_Submission
	 */
	static function rank(array $submissions)
	{
		$byClass = array();
		foreach ($submissions as $submission) {
			$class = $submission->prizeClass
				?: self::classFor((int)$submission->entrantCount);
			$byClass[$class][] = $submission;
		}
		return $byClass;
	}
}
