<?php

/**
 * Pledge, delegate, or revoke.
 *
 * POST Games/pledge
 *   publisherId, streamName
 *   action = pledge | delegate | revoke | sync
 *   [amount]              credits, for pledge
 *   [delegatedTo]         a userId, for delegate
 *
 * Pledges are credits. That is the whole mechanism for an ordinary contest and
 * it needs no chain.
 *
 * When the tournament names a ContestContract, pledging happens on chain from
 * the pledger's own wallet, and `sync` imports what the contract says — we read
 * it rather than being told about it. So the `pledge` action is refused on a
 * linked tournament: accepting a credits pledge there would create weight the
 * contract does not know about.
 *
 * @module Games
 */
function Games_pledge_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'streamName', 'action'), true);
	$publisherId = $_REQUEST['publisherId'];
	$streamName = $_REQUEST['streamName'];
	$action = $_REQUEST['action'];

	$stream = Streams::fetchOne($userId, $publisherId, $streamName, true);
	$tournament = new Games_Tournament();
	$tournament->publisherId = $publisherId;
	$tournament->streamName = $streamName;
	if (!$tournament->retrieve()) {
		throw new Q_Exception_MissingRow(array(
			'table' => 'tournament', 'criteria' => $streamName
		));
	}
	$linked = Games_Contest::linked($tournament);

	if ($action === 'sync') {
		if (!$linked) {
			throw new Q_Exception_BadValue(array(
				'internal' => 'action',
				'problem' => 'this contest is not linked to a contract'
			));
		}
		Q_Response::setSlot('result', Games_Contest::syncPledges($tournament));
		return;
	}

	$pledge = new Games_Pledge();
	$pledge->publisherId = $publisherId;
	$pledge->streamName = $streamName;
	$pledge->userId = $userId;
	$exists = $pledge->retrieve();

	switch ($action) {
		case 'pledge':
			if ($linked) {
				throw new Q_Exception_BadValue(array(
					'internal' => 'action',
					'problem' => 'pledge on chain and then sync; a credits pledge '
						. 'here would create weight the contract does not know about'
				));
			}
			if ($tournament->state === 'settled') {
				throw new Games_Exception_WrongPhase(array('phase' => 'settled'));
			}
			Q_Request::requireFields(array('amount'), true);
			$amount = (float)$_REQUEST['amount'];
			if ($amount <= 0) {
				throw new Q_Exception_BadValue(array(
					'internal' => 'amount',
					'problem' => 'must be positive'
				));
			}
			// transfer(), not Assets::pay(). pay() is a purchase flow that
			// initiates a Stripe charge when credits are short — pledging to a
			// contest should not silently bill a card. transfer() throws
			// Assets_Exception_NotEnoughCredits and stops.
			$communityId = Users::communityId();
			Assets_Credits::transfer(
				$communityId, $amount, 'Games/pledge', $communityId, $userId,
				array(
					'toPublisherId' => $publisherId,
					'toStreamName' => $streamName
				)
			);
			// Adding to an existing pledge, not replacing it.
			$pledge->amount = (float)$pledge->amount + $amount;
			$pledge->weight = Games_Contest::weightFor($tournament, $pledge->amount);
			if (!$pledge->state or $pledge->state === 'revoked') {
				$pledge->state = 'pledged';
			}
			$pledge->save(true);
			break;

		case 'delegate':
			if (!$exists or !in_array($pledge->state, array('pledged', 'delegated'), true)) {
				throw new Games_Exception_WrongPhase(array(
					'phase' => $exists ? $pledge->state : 'none'
				));
			}
			Q_Request::requireFields(array('delegatedTo'), true);
			// Delegating to yourself is how a pledger says they want to judge.
			Users::fetch($_REQUEST['delegatedTo'], true);
			$pledge->delegatedTo = $_REQUEST['delegatedTo'];
			$pledge->state = 'delegated';
			$pledge->save();
			break;

		case 'revoke':
			// The point of the revoke window: a pledger who thinks the stage was
			// rigged pulls out at a penalty. The penalty is burned rather than
			// redistributed — split among those who stay, and everyone still in
			// gains from others revoking, which is backwards.
			if (!$exists) {
				throw new Q_Exception_MissingRow(array(
					'table' => 'pledge', 'criteria' => $userId
				));
			}
			$round = new Games_TournamentRound();
			$round->publisherId = $publisherId;
			$round->streamName = $streamName;
			$round->ordinal = $tournament->currentRound;
			if ($round->retrieve() and $round->state !== 'revoking') {
				throw new Games_Exception_WrongPhase(array('phase' => $round->state));
			}
			$amount = (float)$pledge->amount;
			$pledge->state = 'revoked';
			$pledge->weight = 0;
			$pledge->save();

			if (!$linked) {
				$penalty = (float)Q_Config::get('Games', 'tournament', 'revokePenalty', 0.2);
				$returned = floor($amount * (1 - $penalty));
				if ($returned > 0) {
					// Out of the pool it went into, not minted. grant() would
					// create credits from nothing and the penalty would stop
					// being a penalty in aggregate.
					$communityId = Users::communityId();
					Assets_Credits::transfer(
						$communityId, $returned, 'Games/revoke', $userId, $communityId,
						array(
							'fromPublisherId' => $publisherId,
							'fromStreamName' => $streamName
						)
					);
				}
			}
			// On a linked contest the contract handles the refund; marking the
			// row keeps our weight totals honest until the next sync.
			break;

		default:
			throw new Q_Exception_BadValue(array(
				'internal' => 'action',
				'problem' => "$action is not one of pledge, delegate, revoke, sync"
			));
	}

	$stream->post($userId, array(
		'type' => 'Games/tournament/pledged',
		'content' => '',
		'instructions' => Q::json_encode(array(
			'action' => $action,
			'weight' => (float)$pledge->weight
		))
	), true);

	Q_Response::setSlot('pledge', array(
		'state' => $pledge->state,
		'amount' => (float)$pledge->amount,
		'weight' => (float)$pledge->weight,
		'delegatedTo' => $pledge->delegatedTo,
		'linked' => $linked
	));
}
