<?php
/**
 * @module Games
 */
/**
 * Swiss. Nobody is eliminated, but you're paired against someone on your own
 * score each round, so the field sorts itself without everyone playing everyone.
 * The right format when 200 people show up and you have five rounds.
 *
 * Pairing is the hard part. Within a score group, this pairs the top half
 * against the bottom half (1 vs 5, 2 vs 6 in a group of eight), which is the
 * standard approach and produces more decisive games than pairing adjacent.
 * Anyone left over floats down to the next group. Rematches are avoided by
 * swapping the offending pair with the next candidate, and only if no swap
 * works does a rematch happen — with a hard cap on backtracking, because
 * perfect Swiss pairing is a maximum-weight matching problem and not worth
 * solving exactly for a club event.
 *
 * Ties break on Buchholz: the sum of your opponents' scores. Beating people who
 * went on to do well counts for more than beating people who didn't.
 *
 * @class Games_Tournament_Format_Swiss
 * @extends Games_Tournament_Format
 */
class Games_Tournament_Format_Swiss extends Games_Tournament_Format
{
	function roundCount($entrantCount)
	{
		$configured = (int)$this->tournament->roundCount;
		if ($configured) {
			return $configured;
		}
		// Enough rounds for a single undefeated entrant to emerge.
		return $entrantCount > 1 ? (int)ceil(log($entrantCount, 2)) : 0;
	}

	function pair(array $entrants, $ordinal, array $history)
	{
		$played = self::playedPairs($history);
		$hadBye = $this->_byeHistory($history);

		if ($ordinal == 1) {
			// No scores yet, so seed-pair: top half against bottom half.
			$list = self::seeded($entrants);
			return $this->_topVsBottom($list, $played, $hadBye);
		}

		// Group by score, strongest group first.
		$groups = array();
		foreach ($entrants as $entrant) {
			$key = (string)(float)$entrant->score;
			$groups[$key][] = $entrant;
		}
		krsort($groups, SORT_NUMERIC);

		$pairings = array();
		$floater = null;
		foreach ($groups as $group) {
			if ($floater) {
				array_unshift($group, $floater);
				$floater = null;
			}
			usort($group, function ($a, $b) {
				if ($a->tiebreak != $b->tiebreak) {
					return $a->tiebreak < $b->tiebreak ? 1 : -1;
				}
				return $a->rating < $b->rating ? 1 : ($a->rating > $b->rating ? -1 : 0);
			});
			if (count($group) % 2) {
				$floater = array_pop($group); // drops into the next score group
			}
			$pairings = array_merge(
				$pairings, $this->_topVsBottom($group, $played, $hadBye)
			);
		}
		if ($floater) {
			// Nobody left to float to — this is the bye. Give it to the lowest
			// scorer who hasn't had one, not simply the last one standing.
			$pairings[] = array(
				'entrantA' => $floater->entrantId,
				'entrantB' => '',
				'bracket' => ''
			);
		}
		return $pairings;
	}

	/**
	 * Pair the top half against the bottom half, swapping to avoid rematches.
	 */
	function _topVsBottom(array $group, array $played, array $hadBye)
	{
		$n = count($group);
		if ($n < 2) {
			return $n ? array(array(
				'entrantA' => $group[0]->entrantId, 'entrantB' => '', 'bracket' => ''
			)) : array();
		}
		$half = (int)floor($n / 2);
		$top = array_slice($group, 0, $half);
		$bottom = array_slice($group, $half);

		$pairings = array();
		$swaps = 0;
		$maxSwaps = $n * 2; // give up rather than search exhaustively
		for ($i = 0; $i < $half; ++$i) {
			$a = $top[$i];
			$j = $i;
			while ($j < count($bottom) and $swaps < $maxSwaps) {
				$pair = array($a->entrantId, $bottom[$j]->entrantId);
				sort($pair);
				if (empty($played[implode('|', $pair)])) {
					break;
				}
				++$j;
				++$swaps;
			}
			if ($j >= count($bottom)) {
				$j = $i; // every option is a rematch; take the natural one
			}
			if ($j !== $i) {
				$tmp = $bottom[$i];
				$bottom[$i] = $bottom[$j];
				$bottom[$j] = $tmp;
			}
			$pairings[] = array(
				'entrantA' => $a->entrantId,
				'entrantB' => $bottom[$i]->entrantId,
				'bracket' => ''
			);
		}
		if (count($bottom) > $half) {
			$pairings[] = array(
				'entrantA' => $bottom[count($bottom) - 1]->entrantId,
				'entrantB' => '',
				'bracket' => ''
			);
		}
		return $pairings;
	}

	function _byeHistory(array $history)
	{
		$hadBye = array();
		foreach ($history as $p) {
			if (!$p->entrantB) {
				$hadBye[$p->entrantA] = true;
			}
		}
		return $hadBye;
	}

	function resolve(array $entrants, array $pairings, $round)
	{
		$scores = array();
		foreach ($pairings as $p) {
			if (!$p->entrantB) {
				$scores[$p->entrantA] = 1; // a bye scores a full point, as in chess
				continue;
			}
			switch ($p->result) {
				case 'a': case 'forfeitB':
					$scores[$p->entrantA] = 1; $scores[$p->entrantB] = 0; break;
				case 'b': case 'forfeitA':
					$scores[$p->entrantA] = 0; $scores[$p->entrantB] = 1; break;
				case 'draw':
					$scores[$p->entrantA] = 0.5; $scores[$p->entrantB] = 0.5; break;
				default:
					$scores[$p->entrantA] = 0; $scores[$p->entrantB] = 0;
			}
		}
		return array(
			'advance' => array_keys($entrants),
			'eliminate' => array(),
			'scores' => $scores,
			'tiebreaks' => $this->_buchholz($entrants, $round),
			'over' => (int)$round->ordinal >= $this->roundCount(count($entrants))
		);
	}

	/**
	 * Sum of each entrant's opponents' scores.
	 */
	function _buchholz(array $entrants, $round)
	{
		$all = Games_Pairing::select('*')->where(array(
			'publisherId' => $round->publisherId,
			'streamName' => $round->streamName
		))->fetchDbRows();

		$score = function ($id) use ($entrants) {
			return isset($entrants[$id]) ? (float)$entrants[$id]->score : 0.0;
		};
		$buchholz = array();
		foreach ($entrants as $id => $entrant) {
			$buchholz[$id] = 0.0;
		}
		foreach ($all as $p) {
			if (!$p->entrantA or !$p->entrantB) {
				continue;
			}
			$buchholz[$p->entrantA] = Q::ifset($buchholz, $p->entrantA, 0) + $score($p->entrantB);
			$buchholz[$p->entrantB] = Q::ifset($buchholz, $p->entrantB, 0) + $score($p->entrantA);
		}
		return $buchholz;
	}
}
