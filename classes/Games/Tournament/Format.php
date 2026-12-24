<?php
/**
 * @module Games
 */
/**
 * A tournament format decides two things and nothing else: who plays whom in a
 * round, and who survives it. Everything around that — creating game streams,
 * collecting results, updating scores, settling prizes — is the same for a
 * Swiss chess event and a judged design contest, and lives in Games_Tournament.
 *
 * That split is what makes Intercoin's ContestContract shape fit without a
 * parallel system. A ContestContract stage has no pairings at all; it puts
 * every contestant in front of judges and advances the top few.
 * Games_Tournament_Format_Judged returns an empty pairing list and decides
 * survival from weighted votes, and the rest of the machinery doesn't notice.
 * A contract is optional on top of that, not underneath it.
 *
 * Formats are stateless. Everything they need arrives in $context.
 *
 * @class Games_Tournament_Format
 * @abstract
 */
abstract class Games_Tournament_Format
{
	/**
	 * @property $tournament
	 * @type Games_Tournament
	 */
	public $tournament;

	function __construct($tournament)
	{
		$this->tournament = $tournament;
	}

	/**
	 * How many rounds this format needs for a given entrant count.
	 * Return 0 if the format runs until some condition rather than a fixed count.
	 * @method roundCount
	 * @param {integer} $entrantCount
	 * @return {integer}
	 */
	abstract function roundCount($entrantCount);

	/**
	 * Produce the pairings for a round.
	 *
	 * Return a list of arrays, each with:
	 *   'entrantA' => string
	 *   'entrantB' => string   empty for a bye
	 *   'bracket'  => string   'W', 'L', or '' for single-bracket formats
	 *
	 * Order matters — the index becomes the pairing's slot, and slot order is
	 * how elimination brackets know which winners meet next.
	 *
	 * Return an empty array for a format that has no pairings, like Judged.
	 *
	 * @method pair
	 * @param {array} $entrants Games_Entrant rows, active only, keyed by entrantId
	 * @param {integer} $ordinal the round number, 1-based
	 * @param {array} $history previous pairings, for rematch avoidance
	 * @return {array}
	 */
	abstract function pair(array $entrants, $ordinal, array $history);

	/**
	 * Decide who survives the round.
	 *
	 * Called after every pairing has a result (or, for Judged, after the
	 * judging window closes). Return an array with:
	 *   'advance'   => array of entrantIds continuing
	 *   'eliminate' => array of entrantIds out
	 *   'scores'    => entrantId => points to add to their running score
	 *   'tiebreaks' => entrantId => tiebreak value (optional)
	 *   'over'      => bool, whether the tournament is finished
	 *
	 * @method resolve
	 * @param {array} $entrants
	 * @param {array} $pairings Games_Pairing rows for this round
	 * @param {Games_TournamentRound} $round
	 * @return {array}
	 */
	abstract function resolve(array $entrants, array $pairings, $round);

	/**
	 * Whether this format needs a judging window rather than game results.
	 * When true, Games_Tournament opens the judging and revoke windows on each
	 * round and does not create game streams.
	 * @method isJudged
	 * @return {boolean}
	 */
	function isJudged()
	{
		return false;
	}

	/**
	 * Final placements, once the tournament is over.
	 * Default ranks by score then tiebreak; elimination formats override to rank
	 * by how far each entrant got instead.
	 * @method placements
	 * @param {array} $entrants
	 * @return {array} entrantId => placement, 1 is the winner
	 */
	function placements(array $entrants)
	{
		$sorted = array_values($entrants);
		usort($sorted, function ($a, $b) {
			if ($a->score != $b->score) {
				return $a->score < $b->score ? 1 : -1;
			}
			if ($a->tiebreak != $b->tiebreak) {
				return $a->tiebreak < $b->tiebreak ? 1 : -1;
			}
			return $a->rating < $b->rating ? 1 : -1;
		});
		$placements = array();
		foreach ($sorted as $i => $entrant) {
			$placements[$entrant->entrantId] = $i + 1;
		}
		return $placements;
	}

	/**
	 * Standard bracket seeding order for a bracket of $size slots.
	 * Returns seeds in slot order, so slot 2i meets slot 2i+1 and the top two
	 * seeds can only meet in the final.
	 * @method seedOrder
	 * @static
	 * @param {integer} $size a power of two
	 * @return {array}
	 */
	static function seedOrder($size)
	{
		$order = array(1);
		while (count($order) < $size) {
			$next = array();
			$mirror = count($order) * 2 + 1;
			foreach ($order as $seed) {
				$next[] = $seed;
				$next[] = $mirror - $seed;
			}
			$order = $next;
		}
		return $order;
	}

	/**
	 * Sort entrants into seeding order: explicit seed first, then rating.
	 * @method seeded
	 * @static
	 * @return {array} a list, top seed first
	 */
	static function seeded(array $entrants)
	{
		$list = array_values($entrants);
		usort($list, function ($a, $b) {
			$sa = (int)$a->seed ? (int)$a->seed : PHP_INT_MAX;
			$sb = (int)$b->seed ? (int)$b->seed : PHP_INT_MAX;
			if ($sa !== $sb) {
				return $sa - $sb;
			}
			return $a->rating < $b->rating ? 1 : ($a->rating > $b->rating ? -1 : 0);
		});
		return $list;
	}

	/**
	 * Set of pairs already played, for rematch avoidance.
	 * @method playedPairs
	 * @static
	 * @param {array} $history Games_Pairing rows
	 * @return {array} "a|b" => true, with a and b sorted
	 */
	static function playedPairs(array $history)
	{
		$played = array();
		foreach ($history as $p) {
			if (!$p->entrantA or !$p->entrantB) {
				continue;
			}
			$pair = array($p->entrantA, $p->entrantB);
			sort($pair);
			$played[implode('|', $pair)] = true;
		}
		return $played;
	}
}
