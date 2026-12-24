<?php
/**
 * @module Games
 */
/**
 * Round robin. Everyone plays everyone once, nobody is eliminated, standings
 * decide it.
 *
 * Pairings come from the circle method: fix the first entrant, rotate the rest
 * one position per round, and pair across. With an odd field a phantom entrant
 * is added and whoever draws it sits out that round.
 *
 * Ties break on Sonneborn-Berger — the sum of the scores of everyone you beat,
 * plus half the scores of everyone you drew. It rewards beating the strong
 * rather than the weak, which head-to-head can't do in a multi-way tie.
 *
 * @class Games_Tournament_Format_RoundRobin
 * @extends Games_Tournament_Format
 */
class Games_Tournament_Format_RoundRobin extends Games_Tournament_Format
{
	function roundCount($entrantCount)
	{
		if ($entrantCount < 2) {
			return 0;
		}
		$rounds = $entrantCount % 2 ? $entrantCount : $entrantCount - 1;
		$doubled = Q::ifset(
			$this->tournament->getAllExtras(), 'doubleRoundRobin', false
		);
		return $doubled ? $rounds * 2 : $rounds;
	}

	function pair(array $entrants, $ordinal, array $history)
	{
		$list = self::seeded($entrants);
		$ids = array();
		foreach ($list as $entrant) {
			$ids[] = $entrant->entrantId;
		}
		if (count($ids) < 2) {
			return array();
		}
		if (count($ids) % 2) {
			$ids[] = ''; // phantom; whoever meets it has a bye
		}
		$n = count($ids);
		$cycle = $n - 1;

		// On the second pass through, swap sides so colours even out.
		$r = ((int)$ordinal - 1) % $cycle;
		$swap = (int)floor(((int)$ordinal - 1) / $cycle) % 2;

		// Circle method: index 0 stays put, the rest rotate by r.
		$rotating = array_slice($ids, 1);
		$rotating = array_merge(
			array_slice($rotating, $cycle - $r),
			array_slice($rotating, 0, $cycle - $r)
		);
		$arranged = array_merge(array($ids[0]), $rotating);

		$pairings = array();
		for ($i = 0; $i < $n / 2; ++$i) {
			$a = $arranged[$i];
			$b = $arranged[$n - 1 - $i];
			if (!$a and !$b) {
				continue;
			}
			if (!$a) {
				$a = $b;
				$b = '';
			}
			if ($swap and $b) {
				$tmp = $a; $a = $b; $b = $tmp;
			}
			$pairings[] = array('entrantA' => $a, 'entrantB' => $b, 'bracket' => '');
		}
		return $pairings;
	}

	function resolve(array $entrants, array $pairings, $round)
	{
		$scores = array();
		foreach ($pairings as $p) {
			if (!$p->entrantB) {
				$scores[$p->entrantA] = Q::ifset(
					$this->tournament->getAllExtras(), 'byeScore', 1
				);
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

		// Nobody is eliminated in a round robin; everyone advances until the
		// schedule runs out.
		$advance = array_keys($entrants);
		$total = $this->roundCount(count($entrants));

		return array(
			'advance' => $advance,
			'eliminate' => array(),
			'scores' => $scores,
			'tiebreaks' => $this->_sonnebornBerger($entrants, $round),
			'over' => (int)$round->ordinal >= $total
		);
	}

	/**
	 * Sum of the final scores of everyone this entrant beat, plus half the
	 * scores of everyone they drew. Computed over every pairing so far, so it
	 * gets more meaningful as the event goes on.
	 */
	function _sonnebornBerger(array $entrants, $round)
	{
		$all = Games_Pairing::select('*')->where(array(
			'publisherId' => $round->publisherId,
			'streamName' => $round->streamName
		))->fetchDbRows();

		$score = function ($id) use ($entrants) {
			return isset($entrants[$id]) ? (float)$entrants[$id]->score : 0.0;
		};

		$sb = array();
		foreach ($entrants as $id => $entrant) {
			$sb[$id] = 0.0;
		}
		foreach ($all as $p) {
			if (!$p->entrantA or !$p->entrantB) {
				continue;
			}
			switch ($p->result) {
				case 'a': case 'forfeitB':
					$sb[$p->entrantA] = Q::ifset($sb, $p->entrantA, 0) + $score($p->entrantB);
					break;
				case 'b': case 'forfeitA':
					$sb[$p->entrantB] = Q::ifset($sb, $p->entrantB, 0) + $score($p->entrantA);
					break;
				case 'draw':
					$sb[$p->entrantA] = Q::ifset($sb, $p->entrantA, 0) + $score($p->entrantB) / 2;
					$sb[$p->entrantB] = Q::ifset($sb, $p->entrantB, 0) + $score($p->entrantA) / 2;
					break;
			}
		}
		return $sb;
	}
}
