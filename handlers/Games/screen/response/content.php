<?php

/**
 * The big screen. A read-only view of a round for a projector.
 *
 * GET screen/:publisherId/:roundId  slot: content
 *
 * No login. That is the point — nobody is signing a laptop into an account at
 * the back of a room, and requiring it means the screen doesn't get used, which
 * means the organizer has no proof the thing worked.
 *
 * Access comes from the round stream being publicly readable, not from skipping
 * the check. A private event's round is not on a projector by accident.
 *
 * @module Games
 */
function Games_screen_response_content()
{
	$publisherId = Streams::requestedPublisherId(true);
	// The route carries only the round's id, and a round's name is
	// Games/round/{gameId}/{id}, so try the id under every registered game.
	$roundStreamName = Streams::requestedName(false);
	if (!$roundStreamName) {
		$roundId = Q::ifset(Q_Dispatcher::uri(), 'roundId', null);
		if (!$roundId) {
			throw new Q_Exception_RequiredField(array('field' => 'roundId'));
		}
		foreach (array_keys(Q_Config::get('Games', 'games', array())) as $candidateGameId) {
			$candidate = "Games/round/$candidateGameId/$roundId";
			if (Streams::fetchOne('', $publisherId, $candidate)) {
				$roundStreamName = $candidate;
				break;
			}
		}
		if (!$roundStreamName) {
			throw new Q_Exception_MissingRow(array('table' => 'round', 'criteria' => $roundId));
		}
	}

	// asUserId '' — the anonymous public. If the stream isn't readable at that
	// level, this throws, which is correct.
	$roundStream = Streams::fetchOne('', $publisherId, $roundStreamName, true);
	if (!$roundStream->testReadLevel('content')) {
		throw new Users_Exception_NotAuthorized();
	}

	$state = Games_Round::state($roundStream, '', null, array('counts' => true));
	$gameId = $state['gameId'];
	$phase = $state['phase'];
	$revealed = in_array($phase, array('voting', 'over'), true);
	$exported = $state['entries'];
	$prompt = $state['prompt'];
	$submitted = $state['submitted'];

	// The script redraws the page from this and then reads the round on a
	// timer; the socket is only a quicker way to learn that it should.
	Q_Response::setScriptData('Q.Games.screen', $state);
	$roundStream->addPreloaded('');

	Q_Response::addStylesheet('{{Games}}/css/Games/pages.css');
	Q_Response::addScript('{{Games}}/js/Games/screen.js');
	Q_Response::setSlot('title', $roundStream->title);
	return Q::view('Games/content/screen.php', compact(
		'roundStream', 'gameId', 'phase', 'exported', 'revealed', 'prompt', 'submitted'
	));
}
