<?php

/**
 * Redeem a person intent — someone else's code.
 *
 * POST Games/scan
 *   token
 *   [roundStreamName]     which round this happened during
 *
 * This one IS completed, which is what notifies the scanned person's phone over
 * socket that the scan landed. That notification is the mutual-interest reveal:
 * both screens light up at once, which is the moment the whole check-in premise
 * is betting on.
 *
 * @module Games
 */
function Games_scan_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('token'), true);
	$intent = Users_Intent::fetch($_REQUEST['token'], true);
	if (!$intent->isValid()) {
		throw new Games_Exception_ExpiredCode();
	}
	$instructions = $intent->getAllInstructions();
	if (Q::ifset($instructions, 'scope', null) !== 'person') {
		throw new Q_Exception_BadValue(array(
			'internal' => 'token',
			'problem' => 'that is not a person code'
		));
	}
	$scannedId = $instructions['userId'];

	$hostStream = Streams::fetchOne(
		$userId, $instructions['publisherId'], $instructions['streamName'], true
	);

	// You have to be at the event to meet people at it.
	$participant = $hostStream->participant($userId);
	if (!$participant or $participant->state !== 'participating') {
		throw new Games_Exception_NotCheckedIn();
	}

	$roundStreamName = Q::ifset($_REQUEST, 'roundStreamName', '');
	$result = Games_Event::scan($hostStream, $userId, $scannedId, $roundStreamName);

	// Completing the intent pushes to the scanned person's session.
	$intent->complete(array(
		'scannerId' => $userId,
		'displayName' => Streams::displayName($userId, array('short' => true)),
		'shared' => array_values($result['shared'])
	));

	// Scenes built from what they have in common. Looked up, not generated:
	// both phones are waiting at this exact moment, and an LLM call here would
	// make meeting somebody feel slow. A cache miss shows the interests with no
	// scene, which is still the thing worth showing.
	$suggestions = Games_Scenarios::suggest(
		array_values($result['shared']), 2,
		(int)Q_Config::get('Games', 'scenarios', 'suggestOnScan', 3)
	);

	Q_Response::setSlot('result', array(
		'scannedId' => $scannedId,
		'displayName' => Streams::displayName($scannedId, array('short' => true)),
		'first' => $result['first'],
		'shared' => array_values($result['shared']),
		'connected' => $result['first'],
		'scenarios' => $suggestions
	));
}
