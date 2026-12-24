<?php

/**
 * The page for everything Games at one event: the running round, the earlier
 * ones, the games a director can open, and links to the standings, the
 * photos and the tournaments.
 *
 * GET Games/event/:publisherId/:hostId  slot: content
 *
 * hostId is the last segment of the host stream's name, so a Calendars event
 * Calendars/event/Abc123 is Games/event/{publisherId}/Abc123. A host that is
 * not a Calendars event can be named in full with ?hostStreamName=.
 *
 * @module Games
 */
function Games_event_response_content()
{
	$user = Users::loggedInUser(false);
	$userId = $user ? $user->id : '';
	$publisherId = Streams::requestedPublisherId(true);
	$hostId = Q::ifset(Q_Dispatcher::uri(), 'hostId', null);
	$hostStreamName = Q::ifset($_REQUEST, 'hostStreamName', '');
	if (!$hostStreamName and !$hostId) {
		throw new Q_Exception_RequiredField(array('field' => 'hostId'));
	}
	$host = Games_Round::resolveHost($publisherId, $hostId, $userId, $hostStreamName);
	if (!$host) {
		throw new Q_Exception_MissingRow(array('table' => 'event', 'criteria' => $hostId ?: $hostStreamName));
	}
	if (!$host->testReadLevel('content')) {
		throw new Users_Exception_NotAuthorized();
	}

	Q_Response::addStylesheet('{{Games}}/css/Games/pages.css');
	Q_Response::setSlot('title', $host->title);
	return Q::view('Games/content/event.php', compact('host', 'publisherId'));
}
