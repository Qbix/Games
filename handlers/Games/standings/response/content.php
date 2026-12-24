<?php

/**
 * The standings page for an event, with how each person moved since the last
 * one in the series. Add ?big=1 for the projector.
 *
 * GET Games/standings/:publisherId/:hostId  slot: content
 *
 * @module Games
 */
function Games_standings_response_content()
{
	$user = Users::loggedInUser(false);
	$userId = $user ? $user->id : '';
	$publisherId = Streams::requestedPublisherId(true);
	$hostId = Q::ifset(Q_Dispatcher::uri(), 'hostId', null);
	$host = Games_Round::resolveHost(
		$publisherId, $hostId, $userId, Q::ifset($_REQUEST, 'hostStreamName', '')
	);
	if (!$host) {
		throw new Q_Exception_MissingRow(array('table' => 'event', 'criteria' => $hostId));
	}
	if (!$host->testReadLevel('content')) {
		throw new Users_Exception_NotAuthorized();
	}
	Q_Response::addStylesheet('{{Games}}/css/Games/pages.css');
	Q_Response::setSlot('title', $host->title);
	$big = !empty($_REQUEST['big']);
	return Q::view('Games/content/standings.php', compact('host', 'publisherId', 'big'));
}
