<?php

/**
 * The bracket page for a tournament. Add ?big=1 for the projector.
 *
 * GET Games/bracket/:publisherId/:tournamentId  slot: content
 *
 * @module Games
 */
function Games_bracket_response_content()
{
	$user = Users::loggedInUser(false);
	$userId = $user ? $user->id : '';
	$publisherId = Streams::requestedPublisherId(true);
	$tournamentId = Q::ifset(Q_Dispatcher::uri(), 'tournamentId', null);
	$stream = Games_Round::resolveTournament($publisherId, $tournamentId, $userId);
	if (!$stream) {
		throw new Q_Exception_MissingRow(array('table' => 'tournament', 'criteria' => $tournamentId));
	}
	if (!$stream->testReadLevel('content')) {
		throw new Users_Exception_NotAuthorized();
	}
	Q_Response::addStylesheet('{{Games}}/css/Games/pages.css');
	Q_Response::setSlot('title', $stream->title);
	$big = !empty($_REQUEST['big']);
	return Q::view('Games/content/bracket.php', compact('stream', 'publisherId', 'big'));
}
