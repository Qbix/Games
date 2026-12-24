<?php
/**
 * @module Games
 */
/**
 * Clocks. The deadline lives in a stream attribute (public, one value, cheap to
 * read); each player's remaining time lives in their participant extra, which
 * clients can't write but everyone can read — correct for a chess clock.
 *
 * Timeouts resolve two ways. Lazily, when anyone loads a stream whose deadline
 * has passed: this works with no daemon running, which is the case that matters
 * for a small deployment. Eagerly, via scripts/Games/timeouts.php on cron, for
 * games where nobody may be watching when the clock expires. Both call
 * Games_Clock::expire(), which is idempotent.
 *
 * @class Games_Clock
 * @abstract
 */
abstract class Games_Clock
{
	/**
	 * Stop the mover's clock, credit the increment, and start the next player's.
	 * Call after a move has been accepted but before the stream is saved.
	 *
	 * @method advance
	 * @static
	 * @param {Streams_Stream} $stream
	 * @param {string} $userId the player who just moved
	 * @param {array} $clock config: initial (seconds), increment (seconds)
	 * @param {string} $nextTurn userId or teamId to move next
	 * @return {integer|null} the new deadline as a unix timestamp, or null if untimed
	 */
	static function advance($stream, $userId, array $clock, $nextTurn)
	{
		$initial = (int)Q::ifset($clock, 'initial', 0);
		$increment = (int)Q::ifset($clock, 'increment', 0);
		if (!$initial and !$increment) {
			return null; // untimed game
		}

		$now = time();
		$deadline = (int)$stream->getAttribute('deadline', 0);

		// Charge the mover for the time they actually used. If there was no
		// deadline yet (first move), charge nothing.
		$p = $stream->participant($userId);
		if ($p) {
			$remaining = (int)$p->getExtra('Games/clock', $initial);
			if ($deadline) {
				$used = $remaining - max(0, $deadline - $now);
				$remaining = max(0, $remaining - max(0, $used));
			}
			$p->setExtra('Games/clock', $remaining + $increment);
			$p->save();
		}

		$nextUserId = self::userIdForTurn($stream, $nextTurn);
		if (!$nextUserId) {
			return null;
		}
		$np = $stream->participant($nextUserId);
		$nextRemaining = $np
			? (int)$np->getExtra('Games/clock', $initial)
			: $initial;
		return $now + $nextRemaining;
	}

	/**
	 * Set every player's clock at the start of a game.
	 * @method start
	 * @static
	 */
	static function start($stream, array $userIds, array $clock)
	{
		$initial = (int)Q::ifset($clock, 'initial', 0);
		if (!$initial) {
			return null;
		}
		foreach ($userIds as $userId) {
			$p = $stream->participant($userId);
			if ($p) {
				$p->setExtra('Games/clock', $initial);
				$p->save();
			}
		}
		return time() + $initial;
	}

	/**
	 * Whether the clock on this stream has run out.
	 * @method expired
	 * @static
	 * @return {boolean}
	 */
	static function expired($stream)
	{
		$deadline = (int)$stream->getAttribute('deadline', 0);
		if (!$deadline or $stream->getAttribute('phase') !== 'playing') {
			return false;
		}
		$grace = (int)Q_Config::get('Games', 'timeout', 'graceSeconds', 3);
		return time() > $deadline + $grace;
	}

	/**
	 * End a game whose clock ran out. Idempotent — a second caller finds the
	 * phase already changed and returns false, so the lazy and cron paths can
	 * both fire without racing.
	 *
	 * @method expire
	 * @static
	 * @param {Streams_Stream} $stream
	 * @return {boolean} whether this call was the one that ended it
	 */
	static function expire($stream)
	{
		if (!self::expired($stream)) {
			return false;
		}
		$publisherId = $stream->publisherId;
		$criteria = array('publisherId' => $publisherId, 'name' => $stream->name);
		$begin = Streams_Stream::begin();
		$begin->execute(null, $begin->shard(null, $criteria));
		$r = array();
		$fresh = null;
		try {
			// re-read inside the transaction; another caller may have won
			$fresh = Streams::fetchOne(null, $publisherId, $stream->name, true);
			if ($fresh->getAttribute('phase') !== 'playing') {
				$commit = Streams_Stream::commit();
				$commit->execute(null, $commit->shard(null, $criteria));
				return false;
			}
			$gameId = Games::gameId($fresh->type);
			$engine = Games::engine($gameId);
			$turn = $fresh->getAttribute('turn');
			$loser = self::userIdForTurn($fresh, $turn);

			$r = $engine->timeout(
				$fresh->getAttribute('state', array()),
				$loser,
				Games::secret($publisherId, $fresh->name)
			);

			$fresh->setAttribute(array(
				'state' => $r['state'],
				'turn' => Q::ifset($r, 'turn', ''),
				'phase' => !empty($r['over']) ? 'over' : 'playing',
				'deadline' => 0
			));
			$fresh->save();
			$fresh->post($loser, array(
				'type' => 'Games/game/moved',
				'content' => Q::ifset($r, 'content', 'ran out of time'),
				'instructions' => Q::json_encode(Q::ifset($r, 'public', array()))
			), true);

			if (!empty($r['over'])) {
				Games_Result::record($fresh, $gameId, $r);
				$fresh->post($loser, array(
					'type' => 'Games/game/ended',
					'content' => Q::ifset($r, 'outcome', 'timeout'),
					'instructions' => Q::json_encode(array(
						'outcome' => Q::ifset($r, 'outcome', 'timeout'),
						'winners' => Q::ifset($r, 'winners', array())
					))
				), true);
			}
			$commit = Streams_Stream::commit();
			$commit->execute(null, $commit->shard(null, $criteria));
		} catch (Exception $e) {
			$rollback = Streams_Stream::rollback();
			$rollback->execute(null, $rollback->shard(null, $criteria));
			throw $e;
		}

		// Outside the transaction: Assets_Credits::transfer() opens its own, and
		// a nested BEGIN implicitly commits the outer one.
		if (!empty($r['over'])) {
			try {
				Games_Wager::settle(
					$fresh, Q::ifset($r, 'winners', array()),
					Q::ifset($r, 'outcome', 'timeout')
				);
			} catch (Exception $e) {
				Q::log("Games_Clock: payout failed on {$fresh->name}: "
					. $e->getMessage());
			}
		}
		return true;
	}

	/**
	 * A turn may hold a userId or a teamId. Resolve it to the player on the
	 * clock — for a team, that's whoever the engine put in 'onDeck', falling
	 * back to the first member.
	 * @method userIdForTurn
	 * @static
	 * @return {string|null}
	 */
	static function userIdForTurn($stream, $turn)
	{
		if (!$turn) {
			return null;
		}
		$teams = $stream->getAttribute('teams', array());
		if (!isset($teams[$turn])) {
			return $turn; // it's a userId
		}
		$onDeck = $stream->getAttribute('onDeck', null);
		if ($onDeck and in_array($onDeck, $teams[$turn], true)) {
			return $onDeck;
		}
		return reset($teams[$turn]);
	}
}
