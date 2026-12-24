<?php

/**
 * One tournament: its state, its bracket, and the buttons that fit who is
 * looking — enter or withdraw while it is open, start for its director.
 *
 * GET Games/tournament/:publisherId/:tournamentId  slot: content
 *
 * @module Games
 */
function Games_tournament_response_content()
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
	$tournament = new Games_Tournament();
	$tournament->publisherId = $publisherId;
	$tournament->streamName = $stream->name;
	if (!$tournament->retrieve()) {
		throw new Q_Exception_MissingRow(array('table' => 'tournament', 'criteria' => $stream->name));
	}
	$entrants = $tournament->entrants();
	$entered = false;
	if ($userId) {
		foreach ($entrants as $id => $entrant) {
			if ($entrant->status !== 'withdrawn' and ($id === $userId
				|| in_array($userId, (array)Q::json_decode($entrant->members ?: '[]', true), true))) {
				$entered = true;
			}
		}
	}
	$info = array(
		'publisherId' => $publisherId,
		'streamName' => $stream->name,
		'state' => $tournament->state,
		'format' => $tournament->format,
		'gameId' => $tournament->gameId,
		'entrants' => count($entrants),
		'entrantsMax' => (int)$tournament->entrantsMax,
		'entered' => $entered,
		'canManage' => (bool)($userId and $stream->testAdminLevel('manage')),
		'loggedIn' => (bool)$userId,
		'team' => ($tournament->entrantType === 'team')
	);
	Q_Response::addStylesheet('{{Games}}/css/Games/pages.css');
	Q_Response::addScript('{{Games}}/js/Games/tournament.js');
	Q_Response::setScriptData('Q.Games.tournament', $info);
	Q_Response::setSlot('title', $stream->title);
	return Q::view('Games/content/tournament.php', compact('stream', 'info', 'publisherId'));
}
