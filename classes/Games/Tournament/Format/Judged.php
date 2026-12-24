<?php
/**
 * @module Games
 */
/**
 * A judged contest. No pairings — every contestant produces work during the
 * stage, judges score them, and the top few advance.
 *
 * This is the shape of Intercoin's ContestContract, and the reason the pairing
 * layer and the advancement layer are separate. The round lifecycle here runs
 * entering, playing, judging, revoking, settled, which is the contract's stage
 * lifecycle including the window where pledgers can pull out at a penalty if
 * they think the stage was rigged.
 *
 * Judging weight comes from pledges. A pledger delegates their weight to a
 * judge; the judge's vote carries the sum of what was delegated to them. Votes
 * go through Users_Vote, so Users_Total maintains the aggregate — never compute
 * the totals here.
 *
 * This runs on credits and needs no chain. A tournament may additionally name a
 * ContestContract, and then Games_Contest::syncPledges() imports the pledges it
 * finds there — read from the contract, never asserted by a client. Judging,
 * scoring and advancement are the same code either way.
 *
 * @class Games_Tournament_Format_Judged
 * @extends Games_Tournament_Format
 */
class Games_Tournament_Format_Judged extends Games_Tournament_Format
{
	function isJudged()
	{
		return true;
	}

	function roundCount($entrantCount)
	{
		// Stages are configured, not derived — a contest has as many stages as
		// its organizer (or its contract) says it does.
		return (int)$this->tournament->roundCount;
	}

	function pair(array $entrants, $ordinal, array $history)
	{
		return array(); // everyone competes against the field
	}

	function resolve(array $entrants, array $pairings, $round)
	{
		$publisherId = $round->publisherId;
		$streamName = $round->streamName;

		// Weighted judge scores, aggregated by Users_Total.
		$scores = array();
		foreach ($entrants as $entrantId => $entrant) {
			$total = new Users_Total();
			$total->forType = 'Games/entrant';
			$total->forId = Games_Tournament::voteId(
				$publisherId, $streamName, $round->ordinal, $entrantId
			);
			if ($total->retrieve()) {
				// value is the weighted average judge score; weightTotal is how
				// much weight actually voted. Rank on the average so a
				// well-judged entrant doesn't lose to one who merely attracted
				// more attention, and keep weightTotal as the tiebreak.
				$scores[$entrantId] = (float)$total->value;
				$tiebreaks[$entrantId] = (float)$total->weightTotal;
			} else {
				$scores[$entrantId] = 0.0;
				$tiebreaks[$entrantId] = 0.0;
			}
		}

		$advanceCount = (int)$round->advanceCount;
		if (!$advanceCount) {
			$advanceCount = max(1, (int)floor(count($entrants) / 2));
		}

		arsort($scores);
		$advance = array_slice(array_keys($scores), 0, $advanceCount);
		$eliminate = array_slice(array_keys($scores), $advanceCount);

		// The contract compensates entrants who did the work and didn't place,
		// out of what's left of the pool. Whether that happens is the
		// organizer's call; this records the intent and Games_Tournament pays it.
		$extras = $this->tournament->getAllExtras();
		$consolation = Q::ifset($extras, 'consolation', false);

		return array(
			'advance' => $advance,
			'eliminate' => $eliminate,
			'scores' => $scores,
			'tiebreaks' => isset($tiebreaks) ? $tiebreaks : array(),
			'consolation' => $consolation ? $eliminate : array(),
			'over' => count($advance) <= 1
				|| (int)$round->ordinal >= $this->roundCount(count($entrants))
		);
	}

	/**
	 * Total weight a judge controls: their own pledge plus everything delegated
	 * to them. Undelegated weight does not vote.
	 * @method judgeWeight
	 * @static
	 * @return {float}
	 */
	static function judgeWeight($publisherId, $streamName, $judgeUserId)
	{
		$rows = Games_Pledge::select('weight')->where(array(
			'publisherId' => $publisherId,
			'streamName' => $streamName,
			'delegatedTo' => $judgeUserId,
			'state' => array('pledged', 'delegated')
		))->fetchAll(PDO::FETCH_COLUMN, 0);

		$weight = 0.0;
		foreach ($rows as $w) {
			$weight += (float)$w;
		}
		return $weight;
	}

	/**
	 * Weight that has been withdrawn by pledgers who think a stage was rigged.
	 * Worth surfacing in the UI — a contest where a third of the pool revoked
	 * is telling the next set of entrants something useful.
	 * @method revokedWeight
	 * @static
	 * @return {float}
	 */
	static function revokedWeight($publisherId, $streamName)
	{
		$rows = Games_Pledge::select('weight')->where(array(
			'publisherId' => $publisherId,
			'streamName' => $streamName,
			'state' => 'revoked'
		))->fetchAll(PDO::FETCH_COLUMN, 0);

		$weight = 0.0;
		foreach ($rows as $w) {
			$weight += (float)$w;
		}
		return $weight;
	}
}
