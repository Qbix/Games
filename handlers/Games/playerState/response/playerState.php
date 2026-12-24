<?php

/**
 * The only route by which private state reaches a client.
 *
 * GET Games/playerState?publisherId=...&streamName=...  slot: playerState
 *
 * Scoped to the logged-in user, always. There is no parameter for whose state to
 * fetch, on purpose — an id parameter here is one authorization bug away from
 * handing every player the table's cards.
 *
 * Clients call this on load and again on every socket reconnect.
 * Users_Socket::emitToUser returns false when a user has no clients online and
 * queues nothing, so a player who was offline during a deal learns about it
 * only from here. Compare the returned version against the last one seen to
 * decide whether anything was missed.
 *
 * @module Games
 */
function Games_playerState_response_playerState()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'streamName'), true);
	$publisherId = $_REQUEST['publisherId'];
	$streamName = $_REQUEST['streamName'];

	// Fetching the stream enforces access; a spectator or a stranger gets
	// nothing even though their own state row would be empty anyway.
	$stream = Streams::fetchOne($userId, $publisherId, $streamName, true);
	$participant = $stream->participant($userId);
	if (!$participant or $participant->state !== 'participating') {
		throw new Users_Exception_NotAuthorized();
	}

	$ps = Games::playerState($publisherId, $streamName, $userId);
	return array(
		'content' => $ps['content'],
		'version' => $ps['version'],
		'moveCount' => (int)$stream->getAttribute('moveCount', 0)
	);
}
