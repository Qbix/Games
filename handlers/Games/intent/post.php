<?php

/**
 * Mint the code a person shows, or the code at the door.
 *
 * POST Games/intent
 *   publisherId, streamName    the host stream, usually a Calendars/event
 *   scope                      "venue" for the code at the door (managers only),
 *                              "person" for the code on your own screen
 *
 * Slot: intent = {token, scope}. Games/checkin redeems a venue token and
 * Games/scan redeems a person token.
 * Users_Intent::newIntent() needs a request with a session, so a code cannot
 * be minted from a script; this is the endpoint that does it.
 *
 * @module Games
 */
function Games_intent_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'streamName'), true);
	$hostStream = Streams::fetchOne(
		$userId, $_REQUEST['publisherId'], $_REQUEST['streamName'], true
	);
	$scope = Q::ifset($_REQUEST, 'scope', 'person');

	if ($scope === 'venue') {
		if (!$hostStream->testAdminLevel('manage')) {
			throw new Users_Exception_NotAuthorized();
		}
		$intent = Games_Event::venueIntent($hostStream);
	} else if ($scope === 'person') {
		// You can only show a code for an event you are at.
		$participant = $hostStream->participant($userId);
		if (!$participant or $participant->state !== 'participating') {
			throw new Games_Exception_NotCheckedIn();
		}
		$intent = Games_Event::personIntent($hostStream, $userId);
	} else {
		throw new Q_Exception_BadValue(array(
			'internal' => 'scope', 'problem' => 'use venue or person'
		));
	}

	Q_Response::setSlot('intent', array(
		'token' => $intent->token,
		'scope' => $scope
	));
}
