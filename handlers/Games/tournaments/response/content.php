<?php

/**
 * The tournaments that this viewer can see, newest first.
 *
 * GET Games/tournaments  slot: content
 *
 * @module Games
 */
function Games_tournaments_response_content()
{
	$user = Users::loggedInUser(false);
	$userId = $user ? $user->id : '';

	$rows = Games_Tournament::select('*')
		->orderBy('startedTime', false)
		->limit(60)
		->fetchDbRows();
	$byPublisher = array();
	foreach ($rows as $row) {
		$byPublisher[$row->publisherId][] = $row->streamName;
	}
	$streams = array();
	foreach ($byPublisher as $publisherId => $names) {
		$streams[$publisherId] = Streams::fetch($userId, $publisherId, $names);
	}
	$tournaments = array();
	foreach ($rows as $row) {
		$stream = Q::ifset($streams, $row->publisherId, $row->streamName, null);
		if (!$stream or !$stream->testReadLevel('content')) {
			continue;
		}
		$tournaments[] = array(
			'title' => $stream->title ?: 'Tournament',
			'format' => $row->format,
			'gameId' => $row->gameId,
			'state' => $row->state,
			'entrants' => count($row->entrants()),
			'url' => Games::url('tournament', array('publisherId' => $row->publisherId, 'tournamentId' => Games_Round::idOf($row->streamName)))
		);
	}
	Q_Response::addStylesheet('{{Games}}/css/Games/pages.css');
	return Q::view('Games/content/tournaments.php', compact('tournaments'));
}
