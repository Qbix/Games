<?php
/**
 * @module Games
 */
/**
 * Single elimination. One loss and you're out.
 *
 * Round 1 fills a bracket of the next power of two above the entrant count and
 * gives byes to the top seeds, so an 11-entrant field becomes a 16-slot bracket
 * where seeds 1 through 5 sit out the first round. Later rounds pair survivors
 * in slot order, which is what keeps the bracket a bracket — seeds 1 and 2 can
 * only meet in the final.
 *
 * @class Games_Tournament_Format_SingleElimination
 * @extends Games_Tournament_Format
 */
class Games_Tournament_Format_SingleElimination extends Games_Tournament_Format
{
	function roundCount($entrantCount)
	{
		return $entrantCount > 1 ? (int)ceil(log($entrantCount, 2)) : 0;
	}

	function pair(array $entrants, $ordinal, array $history)
	{
		if ($ordinal == 1) {
			return $this->_firstRound($entrants);
		}
		return $this->_laterRound($entrants, $ordinal, $history);
	}

	function _firstRound(array $entrants)
	{
		$seeded = self::seeded($entrants);
		$n = count($seeded);
		if ($n < 2) {
			return array();
		}
		$size = 1;
		while ($size < $n) {
			$size *= 2;
		}
		$order = self::seedOrder($size);

		// order[i] is the seed number in bracket slot i. Seeds above the entrant
		// count are phantoms; whoever draws one gets a bye.
		$pairings = array();
		for ($i = 0; $i < $size; $i += 2) {
			$seedA = $order[$i];
			$seedB = $order[$i + 1];
			$a = $seedA <= $n ? $seeded[$seedA - 1]->entrantId : '';
			$b = $seedB <= $n ? $seeded[$seedB - 1]->entrantId : '';
			if (!$a and !$b) {
				continue; // both phantoms, slot collapses
			}
			if (!$a) {
				$a = $b;
				$b = '';
			}
			$pairings[] = array('entrantA' => $a, 'entrantB' => $b, 'bracket' => '');
		}
		return $pairings;
	}

	function _laterRound(array $entrants, $ordinal, array $history)
	{
		// Survivors in the slot order of the round they just came through.
		// Pairing adjacent survivors is what preserves the bracket shape.
		$previous = array();
		foreach ($history as $p) {
			if ((int)$p->ordinal === (int)$ordinal - 1) {
				$previous[(int)$p->slot] = $p;
			}
		}
		ksort($previous);

		$survivors = array();
		foreach ($previous as $p) {
			$winner = Games_Tournament::winnerOf($p);
			if ($winner and isset($entrants[$winner])) {
				$survivors[] = $winner;
			}
		}

		$pairings = array();
		for ($i = 0; $i < count($survivors); $i += 2) {
			$pairings[] = array(
				'entrantA' => $survivors[$i],
				'entrantB' => isset($survivors[$i + 1]) ? $survivors[$i + 1] : '',
				'bracket' => ''
			);
		}
		return $pairings;
	}

	function resolve(array $entrants, array $pairings, $round)
	{
		$advance = array();
		$eliminate = array();
		$scores = array();

		foreach ($pairings as $p) {
			$winner = Games_Tournament::winnerOf($p);
			$loser = Games_Tournament::loserOf($p);
			if ($winner) {
				$advance[] = $winner;
				$scores[$winner] = $p->entrantB ? 1 : 0; // a bye is not a win
			}
			if ($loser) {
				$eliminate[] = $loser;
			}
		}

		return array(
			'advance' => $advance,
			'eliminate' => $eliminate,
			'scores' => $scores,
			'over' => count($advance) <= 1
		);
	}

	/**
	 * Rank by how far each entrant got, then by seed within a round. Score is
	 * the wrong ranking for elimination — a lucky bracket and a hard one produce
	 * the same number of wins for very different runs.
	 */
	function placements(array $entrants)
	{
		$list = array_values($entrants);
		usort($list, function ($a, $b) {
			$ra = (int)$a->eliminatedRound ? (int)$a->eliminatedRound : PHP_INT_MAX;
			$rb = (int)$b->eliminatedRound ? (int)$b->eliminatedRound : PHP_INT_MAX;
			if ($ra !== $rb) {
				return $rb - $ra; // survived longer ranks higher
			}
			$sa = (int)$a->seed ? (int)$a->seed : PHP_INT_MAX;
			$sb = (int)$b->seed ? (int)$b->seed : PHP_INT_MAX;
			return $sa - $sb;
		});
		$placements = array();
		foreach ($list as $i => $entrant) {
			$placements[$entrant->entrantId] = $i + 1;
		}
		return $placements;
	}
}
