<?php

/**
 * The lobby page — the games that have tables, or the open tables of one.
 *
 * GET Games/lobby/:gameId  slot: content
 *
 * A round game (a caption battle, two truths and a lie) has no tables. It is
 * played at an event, from the Games card on the event page, so the lobby says
 * so rather than offering a table that Games/start could not deal.
 *
 * @module Games
 */
function Games_lobby_response_content()
{
	$user = Users::loggedInUser(false);
	$userId = $user ? $user->id : '';
	$communityId = Users::communityId();
	$gameId = Q::ifset(Q_Dispatcher::uri(), 'gameId', Q::ifset($_REQUEST, 'gameId', null));

	$all = Q_Config::get('Games', 'games', array());
	$games = Games_Lobby::tableGames();
	$rounds = array_diff_key($all, $games);
	Q_Response::addStylesheet('{{Games}}/css/Games/pages.css');
	if (!$gameId) {
		return Q::view('Games/content/lobby.php', compact('games', 'rounds', 'communityId'));
	}
	if (empty($all[$gameId])) {
		throw new Games_Exception_NoSuchGame(compact('gameId'));
	}
	if (isset($rounds[$gameId])) {
		return Q::view('Games/content/lobby.php', compact('games', 'rounds', 'gameId', 'communityId'));
	}

	$lobbyName = "Games/lobby/$gameId";
	$lobby = Streams::fetchOneOrCreate($userId, $communityId, $lobbyName, array(
		'fields' => array(
			'type' => 'Games/lobby',
			'title' => Q::ifset($games, $gameId, 'title', $gameId)
		),
		'skipAccess' => true
	));
	Q_Response::setScriptData('Q.Games.gameId', $gameId);
	Q_Response::setScriptData('Q.Games.config', $games[$gameId]);
	$lobby->addPreloaded($userId);
	return Q::view('Games/content/lobby.php', compact(
		'gameId', 'lobby', 'communityId', 'games', 'rounds'
	));
}
