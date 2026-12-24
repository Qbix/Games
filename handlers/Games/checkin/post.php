<?php

/**
 * Redeem a venue intent — the code at the door.
 *
 * POST Games/checkin
 *   token          from the QR code
 *
 * The venue intent is not completed on redemption. Users_Intent::complete()
 * closes an intent, and this one is scanned by everyone who walks in. Completing
 * it would let the first arrival lock out the room.
 *
 * @module Games
 */
function Games_checkin_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('token'), true);
	$intent = Users_Intent::fetch($_REQUEST['token'], true);
	if (!$intent->isValid()) {
		throw new Games_Exception_ExpiredCode();
	}
	$instructions = $intent->getAllInstructions();
	if (Q::ifset($instructions, 'scope', null) !== 'venue') {
		throw new Q_Exception_BadValue(array(
			'internal' => 'token',
			'problem' => 'that is not a venue code'
		));
	}

	$hostStream = Streams::fetchOne(
		$userId, $instructions['publisherId'], $instructions['streamName'], true
	);
	$first = Games_Event::checkin($hostStream, $userId);

	// Attribution. The printed link carries ?sourceId=, but a QR scanned from a
	// phone camera may land here without ever hitting the landing page.
	// Metrics is optional. An app that does not list it among its plugins has no
	// Metrics classes to call, and a door scan should not fail for want of them.
	if (class_exists('Metrics_Tracker') and class_exists('Metrics_Hit')) {
		$tracker = Games_Event::tracker($hostStream);
		Metrics_Hit::register('Games/checkin', $tracker->id);
	}

	$hostStream->addPreloaded($userId);

	Q_Response::setSlot('result', array(
		'publisherId' => $hostStream->publisherId,
		'streamName' => $hostStream->name,
		'title' => $hostStream->title,
		'first' => $first,
		'interests' => array_values(Games_Event::interests($hostStream)),
		'selected' => array_values(Games_Event::interestsOf($hostStream, $userId))
	));
}
