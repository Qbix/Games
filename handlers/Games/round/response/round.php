<?php

/**
 * The state of one activity round, as this viewer may see it.
 *
 * GET Games/round?publisherId=&roundStreamName=  slot: round
 *
 * Counts during submitting, the entries once voting opens, the answer key only
 * when the round is over. The Games/round tool and the activity tools
 * (Games/caption and the others) redraw from this on every phase change.
 *
 * @module Games
 */
function Games_round_response_round()
{
	$user = Users::loggedInUser(false);
	$userId = $user ? $user->id : '';

	Q_Request::requireFields(array('publisherId', 'roundStreamName'), true);
	$publisherId = $_REQUEST['publisherId'];
	$roundStreamName = $_REQUEST['roundStreamName'];

	$round = Streams::fetchOne($userId, $publisherId, $roundStreamName, true);
	if (!$round->testReadLevel('content')) {
		throw new Users_Exception_NotAuthorized();
	}
	// The projector page is public and shows the running tally, so it asks
	// for it. A phone never does, because a tally tells people whom to join.
	return Games_Round::state($round, $userId, null, array(
		'counts' => !empty($_REQUEST['projector'])
	));
}
