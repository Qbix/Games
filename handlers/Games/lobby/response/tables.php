<?php

/**
 * The open tables of a table game, for the Games/lobby tool.
 *
 * GET Games/lobby?gameId=  slot: tables
 *
 * @module Games
 */
function Games_lobby_response_tables()
{
	$user = Users::loggedInUser(false);
	$userId = $user ? $user->id : '';
	Q_Request::requireFields(array('gameId'), true);
	$gameId = $_REQUEST['gameId'];
	if (!Games_Lobby::tableGames() or !array_key_exists($gameId, Games_Lobby::tableGames())) {
		throw new Games_Exception_NoSuchGame(compact('gameId'));
	}
	return array(
		'gameId' => $gameId,
		'tables' => Games_Lobby::tables(Users::communityId(), $gameId, $userId)
	);
}
