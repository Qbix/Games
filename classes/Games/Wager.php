<?php
/**
 * @module Games
 */
/**
 * Wagers: taking stakes before a game and paying the pot out after.
 *
 * Three things about the Assets API drive the design here.
 *
 * `Assets::pay()` is a purchase flow. It defaults to USD and, when the user is
 * short on credits, initiates a Stripe charge to top them up. That is right for
 * buying a course and wrong for joining a poker hand — nobody expects their card
 * to be billed because they sat down at a table. So wagers use
 * `Assets_Credits::transfer()`, which throws `Assets_Exception_NotEnoughCredits`
 * and stops.
 *
 * `Assets_Credits::spend()` has no `toUserId` — it burns the credits. A pot has
 * to be somewhere, so the stake is transferred to the community and transferred
 * back out at settlement. Both legs land in `assets_credits`, so the whole pot is
 * auditable as a ledger, not inferred from a stream attribute.
 *
 * `transfer()` opens its own transaction (`'begin' => true` when it locks the
 * payer's balance stream). A nested BEGIN implicitly commits the outer one in
 * MySQL, so none of this may run inside a `Streams_Stream::begin()` block.
 * Collect before the deal transaction opens; settle after it commits.
 *
 * @class Games_Wager
 * @abstract
 */
abstract class Games_Wager
{
	/**
	 * Take everyone's stake into the pot.
	 *
	 * Balances are checked for the whole table before anything moves. That
	 * doesn't make it atomic — someone can spend elsewhere between the check and
	 * the transfer — so a partial failure refunds whoever already paid. The
	 * precheck is there so the common case fails before any money moves at all,
	 * not because the refund path is unreachable.
	 *
	 * Must be called BEFORE opening a Streams transaction.
	 *
	 * @method collect
	 * @static
	 * @param {Streams_Stream} $stream the game stream
	 * @param {array} $userIds
	 * @param {float} $amount per player
	 * @return {float} the pot
	 */
	static function collect($stream, array $userIds, $amount)
	{
		$amount = (float)$amount;
		if ($amount <= 0 or !$userIds) {
			return 0;
		}
		$communityId = Users::communityId();

		foreach ($userIds as $userId) {
			$have = (float)Assets_Credits::amount($communityId, $userId);
			if ($have < $amount) {
				throw new Assets_Exception_NotEnoughCredits(array(
					'missing' => $amount - $have
				));
			}
		}

		$paid = array();
		try {
			foreach ($userIds as $userId) {
				Assets_Credits::transfer(
					$communityId, $amount, 'Games/wager', $communityId, $userId,
					array(
						'toPublisherId' => $stream->publisherId,
						'toStreamName' => $stream->name
					)
				);
				$paid[] = $userId;
			}
		} catch (Exception $e) {
			foreach ($paid as $userId) {
				try {
					Assets_Credits::transfer(
						$communityId, $amount, 'Games/wager/refund', $userId, $communityId
					);
				} catch (Exception $inner) {
					// Log and keep refunding the rest. One stuck refund must not
					// strand the others' money.
					Q::log("Games_Wager: refund failed for $userId on "
						. "{$stream->name}: " . $inner->getMessage());
				}
			}
			throw $e;
		}

		$pot = $amount * count($userIds);
		$stream->setAttribute('pot', $pot);
		$stream->setAttribute('potSettled', false);
		return $pot;
	}

	/**
	 * Pay the pot out. Idempotent — a second call finds potSettled and returns 0,
	 * which matters because a game can end through the move handler and through
	 * the clock, and both call this.
	 *
	 * Must be called AFTER the Streams transaction commits.
	 *
	 * @method settle
	 * @static
	 * @param {Streams_Stream} $stream
	 * @param {array} $winners userIds, or team ids
	 * @param {string} $outcome win, draw, timeout, abandoned
	 * @return {float} how much was paid out
	 */
	static function settle($stream, array $winners, $outcome)
	{
		$pot = (float)$stream->getAttribute('pot', 0);
		if ($pot <= 0 or $stream->getAttribute('potSettled', false)) {
			return 0;
		}
		$communityId = Users::communityId();
		$wager = (float)$stream->getAttribute('wager', 0);

		// Resolve team ids to the people who actually get paid.
		$teams = $stream->getAttribute('teams', array());
		$payees = array();
		foreach ($winners as $winner) {
			if (isset($teams[$winner])) {
				$payees = array_merge($payees, $teams[$winner]);
			} else {
				$payees[] = $winner;
			}
		}
		$payees = array_values(array_unique($payees));

		// A draw, an abandonment, or a game with no identifiable winner returns
		// every stake. Keeping the pot because nobody won it would make
		// abandoning the most profitable move available to the house.
		if (!$payees or in_array($outcome, array('draw', 'abandoned'), true)) {
			$participants = Streams_Participant::getUserIds(
				$stream->publisherId, $stream->name, 'participating'
			);
			$payees = $participants;
			$shares = array();
			foreach ($payees as $userId) {
				$shares[$userId] = $wager;
			}
		} else {
			// Credits are whole numbers in practice; floor the split and give the
			// remainder to the first winner rather than losing it to rounding.
			$each = floor($pot / count($payees));
			$shares = array();
			foreach ($payees as $userId) {
				$shares[$userId] = $each;
			}
			$remainder = $pot - ($each * count($payees));
			if ($remainder > 0) {
				$shares[$payees[0]] += $remainder;
			}
		}

		$paidOut = 0;
		foreach ($shares as $userId => $share) {
			if ($share <= 0) {
				continue;
			}
			try {
				Assets_Credits::transfer(
					$communityId, $share, 'Games/wager/payout', $userId, $communityId,
					array(
						'fromPublisherId' => $stream->publisherId,
						'fromStreamName' => $stream->name
					)
				);
				$paidOut += $share;
			} catch (Exception $e) {
				// Mark nothing settled and rethrow: a half-paid pot must be
				// visible, not silently closed. The organizer can retry.
				Q::log("Games_Wager: payout failed for $userId on "
					. "{$stream->name}: " . $e->getMessage());
				throw $e;
			}
		}

		$stream->setAttribute('potSettled', true);
		$stream->setAttribute('paidOut', $paidOut);
		$stream->save();

		$stream->post($stream->publisherId, array(
			'type' => 'Games/game/settled',
			'content' => '',
			'instructions' => Q::json_encode(array(
				'pot' => $pot,
				'paidOut' => $paidOut,
				'shares' => $shares,
				'outcome' => $outcome
			))
		), true);

		return $paidOut;
	}

	/**
	 * Return every stake — for a table that never started, or one cancelled.
	 * @method cancel
	 * @static
	 * @return {float}
	 */
	static function cancel($stream)
	{
		return self::settle($stream, array(), 'abandoned');
	}
}
