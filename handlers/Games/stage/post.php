<?php

/**
 * Advance a round by hand. Directors need this for the cases automation can't
 * see: a no-show, a disputed result, a stage that should close early.
 *
 * POST Games/stage
 *   publisherId, streamName
 *   action = start | judging | forfeit | close | settle
 *   [ordinal]        defaults to the current round
 *   [entrantId]      for forfeit
 *
 * @module Games
 */
function Games_stage_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'streamName', 'action'), true);
	$publisherId = $_REQUEST['publisherId'];
	$streamName = $_REQUEST['streamName'];
	$action = $_REQUEST['action'];

	$stream = Streams::fetchOne($userId, $publisherId, $streamName, true);
	if (!$stream->testAdminLevel('manage')) {
		throw new Users_Exception_NotAuthorized();
	}

	$tournament = new Games_Tournament();
	$tournament->publisherId = $publisherId;
	$tournament->streamName = $streamName;
	if (!$tournament->retrieve()) {
		throw new Q_Exception_MissingRow(array(
			'table' => 'tournament', 'criteria' => $streamName
		));
	}
	$ordinal = (int)Q::ifset($_REQUEST, 'ordinal', $tournament->currentRound);

	switch ($action) {
		case 'start':
			$round = $tournament->start($userId);
			Q_Response::setSlot('result', array(
				'ordinal' => $round->ordinal,
				'state' => $round->state
			));
			return;

		case 'judging':
			// Close the work window early and open judging.
			$round = _Games_stage_fetch($tournament, $ordinal);
			$round->state = 'judging';
			$round->judgingTime = time();
			$round->save();
			Q_Response::setSlot('result', array('state' => 'judging'));
			return;

		case 'forfeit':
			Q_Request::requireFields(array('entrantId'), true);
			_Games_stage_forfeit($tournament, $ordinal, $_REQUEST['entrantId']);
			Q_Response::setSlot('result', array('forfeited' => true));
			return;

		case 'close':
			$round = $tournament->closeRound($userId, $ordinal);
			Q_Response::setSlot('result', array(
				'ordinal' => $round->ordinal,
				'state' => $round->state,
				'currentRound' => $tournament->currentRound
			));
			return;

		case 'settle':
			$tournament->settle($userId);
			Q_Response::setSlot('result', array('state' => 'settled'));
			return;

		default:
			throw new Q_Exception_BadValue(array(
				'internal' => 'action',
				'problem' => "$action is not one of start, judging, forfeit, close, settle"
			));
	}
}

function _Games_stage_fetch($tournament, $ordinal)
{
	$round = new Games_TournamentRound();
	$round->publisherId = $tournament->publisherId;
	$round->streamName = $tournament->streamName;
	$round->ordinal = $ordinal;
	if (!$round->retrieve()) {
		throw new Q_Exception_MissingRow(array(
			'table' => 'round', 'criteria' => "ordinal $ordinal"
		));
	}
	return $round;
}

function _Games_stage_forfeit($tournament, $ordinal, $entrantId)
{
	$pairings = Games_Pairing::select('*')->where(array(
		'publisherId' => $tournament->publisherId,
		'streamName' => $tournament->streamName,
		'ordinal' => $ordinal,
		'result' => 'pending'
	))->fetchDbRows();

	foreach ($pairings as $p) {
		if ($p->entrantA === $entrantId) {
			$p->result = 'forfeitA';
			$p->scoreA = 0; $p->scoreB = 1;
		} else if ($p->entrantB === $entrantId) {
			$p->result = 'forfeitB';
			$p->scoreA = 1; $p->scoreB = 0;
		} else {
			continue;
		}
		$p->reportedTime = time();
		$p->save();
	}
	if ($tournament->pendingCount($ordinal) === 0) {
		$tournament->closeRound($tournament->publisherId, $ordinal);
	}
}
