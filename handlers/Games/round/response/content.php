<?php

/**
 * The page for one round: the prompt, the entry form or the voting list for
 * its phase, and the director's buttons.
 *
 * GET Games/play/:gameId/:publisherId/:roundId  slot: content
 *
 * The route carries the game and the round's short id, and the round's name is
 * Games/round/{gameId}/{id}. Everything on the page is drawn by the
 * Games/round tool from the Games/round slot, so a page opened from a link and
 * the same round inside an event page behave identically.
 *
 * @module Games
 */
function Games_round_response_content()
{
	$user = Users::loggedInUser(false);
	$userId = $user ? $user->id : '';
	$publisherId = Streams::requestedPublisherId(true);
	$uri = Q_Dispatcher::uri();
	$gameId = Q::ifset($uri, 'gameId', null);
	$roundId = Q::ifset($uri, 'roundId', null);
	if (!$gameId or !$roundId) {
		throw new Q_Exception_RequiredField(array('field' => 'gameId and roundId'));
	}
	if (!Q_Config::get('Games', 'games', $gameId, null)) {
		throw new Games_Exception_NoSuchGame(compact('gameId'));
	}
	$roundStreamName = "Games/round/$gameId/$roundId";
	$round = Streams::fetchOne($userId, $publisherId, $roundStreamName);
	if (!$round) {
		throw new Q_Exception_MissingRow(array('table' => 'round', 'criteria' => $roundId));
	}
	if (!$round->testReadLevel('content')) {
		throw new Users_Exception_NotAuthorized();
	}
	$state = Games_Round::state($round, $userId);

	Q_Response::addStylesheet('{{Games}}/css/Games/pages.css');
	Q_Response::setScriptData('Q.Games.round', array(
		'publisherId' => $publisherId,
		'streamName' => $roundStreamName
	));
	$title = $round->title ?: Q::ifset($state, 'title', $gameId);
	Q_Response::setSlot('title', $title);
	return Q::view('Games/content/round.php', compact('state', 'title', 'publisherId', 'roundStreamName'));
}
