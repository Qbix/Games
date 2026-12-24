<?php

/**
 * Open a new game — a table nobody is sitting at yet.
 *
 * POST Games/game
 *   gameId                       which registered game
 *   publisherId                  lobby publisher, defaults to the community
 *   [title]                      what to call this table
 *   [teams]                      1 to use teams, defaults to the game's config
 *   [wager]                      credits each player stakes, 0 for none
 *
 * Creates the stream in phase "waiting" and relates it to the lobby. Nothing
 * is dealt and no engine runs until Games/start.
 *
 * @module Games
 */
function Games_game_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('gameId'), true);
	$gameId = $_REQUEST['gameId'];
	$config = Q_Config::get('Games', 'games', $gameId, null);
	if (!$config) {
		throw new Games_Exception_NoSuchGame(compact('gameId'));
	}

	$communityId = Users::communityId();
	$lobbyPublisherId = Q::ifset($_REQUEST, 'publisherId', $communityId);
	$lobbyName = "Games/lobby/$gameId";
	$wager = (int)Q::ifset($_REQUEST, 'wager', 0);

	$type = "Games/game/$gameId";
	$stream = Streams::create($userId, $userId, $type, Games::levels('Games/game') + array(
		'title' => Q::ifset($_REQUEST, 'title', Q::ifset($config, 'title', $gameId)),
		'attributes' => Q::json_encode(array(
			'gameId' => $gameId,
			'phase' => 'waiting',
			'turn' => '',
			'moveCount' => 0,
			'state' => array(),
			'teams' => array(),
			'wager' => $wager,
			'host' => $userId
		))
	), array(
		'relate' => array(
			'publisherId' => $lobbyPublisherId,
			'streamName' => $lobbyName,
			'type' => 'Games/game',
			'weight' => time()
		),
		'skipAccess' => false
	));

	// The host is a player, not just an owner.
	$stream->join(array('userId' => $userId, 'subscribed' => true));

	Q_Response::setSlot('stream', $stream->exportArray());
}
