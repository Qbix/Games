<?php

/**
 * The Games card for a host stream: its rounds, the one that is running, and
 * for a director the games that can be opened.
 *
 * GET Games/host?publisherId=&hostStreamName=  slot: host
 *
 * The host is any stream the app has — a Calendars/event, a community, a chat.
 * Its type is never checked, the same as in Games/play.
 *
 * @module Games
 */
function Games_host_response_host()
{
	$user = Users::loggedInUser(false);
	$userId = $user ? $user->id : '';

	Q_Request::requireFields(array('publisherId', 'hostStreamName'), true);
	$host = Streams::fetchOne($userId, $_REQUEST['publisherId'], $_REQUEST['hostStreamName'], true);
	if (!$host->testReadLevel('content')) {
		throw new Users_Exception_NotAuthorized();
	}
	return Games_Round::hostState($host, $userId);
}
