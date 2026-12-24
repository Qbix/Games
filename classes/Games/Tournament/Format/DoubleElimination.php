<?php
/**
 * @module Games
 */
/**
 * Double elimination. Two losses and you're out.
 *
 * This pairs by loss count rather than maintaining a fixed drop-down bracket:
 * each round, the undefeated play each other (the W bracket) and the
 * once-beaten play each other (the L bracket), and anyone reaching two losses
 * is eliminated. When one entrant remains on each side, they meet in the grand
 * final, and if the L-bracket entrant wins it they've levelled the loss count,
 * so a reset final follows.
 *
 * Functionally this is double elimination and it handles any entrant count
 * without byes cascading through a rigid structure. It differs from a drawn
 * bracket in that two entrants can meet twice before the final, which a strict
 * drop-down chart avoids. If a printed bracket matters more than the flexibility,
 * this is the class to replace.
 *
 * @class Games_Tournament_Format_DoubleElimination
 * @extends Games_Tournament_Format
 */
class Games_Tournament_Format_DoubleElimination extends Games_Tournament_Format
{
	function roundCount($entrantCount)
	{
		// Roughly 2*log2(n), plus the possible reset final.
		return $entrantCount > 1
			? (int)ceil(log($entrantCount, 2)) * 2 + 1
			: 0;
	}

	function pair(array $entrants, $ordinal, array $history)
	{
		$played = self::playedPairs($history);
		$winners = array();
		$losers = array();
		foreach (self::seeded($entrants) as $entrant) {
			if ((int)$entrant->losses === 0) {
				$winners[] = $entrant;
			} else if ((int)$entrant->losses === 1) {
				$losers[] = $entrant;
			}
		}

		// Grand final: one left on each side.
		if (count($winners) === 1 and count($losers) === 1) {
			return array(array(
				'entrantA' => $winners[0]->entrantId,
				'entrantB' => $losers[0]->entrantId,
				'bracket' => 'F'
			));
		}

		return array_merge(
			$this->_pairGroup($winners, 'W', $played),
			$this->_pairGroup($losers, 'L', $played)
		);
	}

	/**
	 * Pair a loss-count group, preferring opponents they haven't met. Greedy:
	 * take the top unpaired entrant, give them the strongest remaining opponent
	 * they haven't played, and fall back to a rematch only if every remaining
	 * option is one.
	 */
	function _pairGroup(array $group, $bracket, array $played)
	{
		$pairings = array();
		$pool = $group;
		while (count($pool) > 1) {
			$a = array_shift($pool);
			$chosen = null;
			foreach ($pool as $i => $candidate) {
				$pair = array($a->entrantId, $candidate->entrantId);
				sort($pair);
				if (empty($played[implode('|', $pair)])) {
					$chosen = $i;
					break;
				}
			}
			if ($chosen === null) {
				$chosen = 0; // everyone left is a rematch; take the top one
			}
			$b = $pool[$chosen];
			array_splice($pool, $chosen, 1);
			$pairings[] = array(
				'entrantA' => $a->entrantId,
				'entrantB' => $b->entrantId,
				'bracket' => $bracket
			);
		}
		if (count($pool) === 1) {
			$pairings[] = array(
				'entrantA' => $pool[0]->entrantId,
				'entrantB' => '',
				'bracket' => $bracket
			);
		}
		return $pairings;
	}

	function resolve(array $entrants, array $pairings, $round)
	{
		$advance = array();
		$eliminate = array();
		$scores = array();
		$losses = array();

		foreach ($pairings as $p) {
			$winner = Games_Tournament::winnerOf($p);
			$loser = Games_Tournament::loserOf($p);
			if ($winner) {
				$advance[] = $winner;
				$scores[$winner] = $p->entrantB ? 1 : 0;
			}
			if (!$loser) {
				continue;
			}
			$current = isset($entrants[$loser]) ? (int)$entrants[$loser]->losses : 0;
			$losses[$loser] = $current + 1;
			if ($losses[$loser] >= 2) {
				$eliminate[] = $loser;
			} else {
				$advance[] = $loser; // drops to the L bracket, still alive
			}
		}

		// The grand final is only decisive if the undefeated entrant wins it.
		// Otherwise both have one loss and a reset final follows, which the
		// pairing pass produces on its own next round.
		$remaining = count($advance);

		return array(
			'advance' => $advance,
			'eliminate' => $eliminate,
			'scores' => $scores,
			'losses' => $losses,
			'over' => $remaining <= 1
		);
	}

	function placements(array $entrants)
	{
		$list = array_values($entrants);
		usort($list, function ($a, $b) {
			$ra = (int)$a->eliminatedRound ? (int)$a->eliminatedRound : PHP_INT_MAX;
			$rb = (int)$b->eliminatedRound ? (int)$b->eliminatedRound : PHP_INT_MAX;
			if ($ra !== $rb) {
				return $rb - $ra;
			}
			if ($a->score != $b->score) {
				return $a->score < $b->score ? 1 : -1;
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
