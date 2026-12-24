<?php

/**
 * The page for one table of a match game. The game's own tool draws the board;
 * Games/board holds the stream, the hands and the moves for it.
 *
 * GET Games/game/:gameId/:publisherId/:gameStreamId  slot: content
 *
 * @module Games
 */
function Games_game_response_content()
{
	$user = Users::loggedInUser(false);
	$userId = $user ? $user->id : '';
	$publisherId = Streams::requestedPublisherId(true);
	$uri = Q_Dispatcher::uri();
	$gameId = Q::ifset($uri, 'gameId', null);
	$gameStreamId = Q::ifset($uri, 'gameStreamId', null);
	if (!$gameId or !$gameStreamId) {
		throw new Q_Exception_RequiredField(array('field' => 'gameId and gameStreamId'));
	}
	$config = Q_Config::get('Games', 'games', $gameId, null);
	if (!$config) {
		throw new Games_Exception_NoSuchGame(compact('gameId'));
	}
	$streamName = "Games/game/$gameId/$gameStreamId";
	$stream = Streams::fetchOne($userId, $publisherId, $streamName);
	if (!$stream) {
		throw new Q_Exception_MissingRow(array('table' => 'game', 'criteria' => $gameStreamId));
	}
	if (!$stream->testReadLevel('content')) {
		throw new Users_Exception_NotAuthorized();
	}
	Q_Response::addStylesheet('{{Games}}/css/Games/pages.css');
	Q_Response::setSlot('title', $stream->title ?: Q::ifset($config, 'title', $gameId));
	return Q::view('Games/content/game.php', compact('stream', 'publisherId', 'config'));
}
