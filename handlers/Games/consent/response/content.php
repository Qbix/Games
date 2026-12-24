<?php

/**
 * Where a person says whether, and in what kind of scene, they may appear in
 * the photos generated at an event.
 *
 * GET Games/consent/:publisherId/:hostId  slot: content
 *
 * The page reads the person's current answer and the Games/consent script
 * posts changes to Games/consent. Leaving a scene requirement empty means any
 * scene; a requirement narrows it, as the handler describes.
 *
 * @module Games
 */
function Games_consent_response_content()
{
	$user = Users::loggedInUser(false);
	$userId = $user ? $user->id : '';
	$publisherId = Streams::requestedPublisherId(true);
	$hostId = Q::ifset(Q_Dispatcher::uri(), 'hostId', null);
	$host = Games_Round::resolveHost(
		$publisherId, $hostId, $userId, Q::ifset($_REQUEST, 'hostStreamName', '')
	);
	if (!$host) {
		throw new Q_Exception_MissingRow(array('table' => 'event', 'criteria' => $hostId));
	}
	if (!$host->testReadLevel('content')) {
		throw new Users_Exception_NotAuthorized();
	}
	$current = null;
	if ($userId) {
		$consent = new Games_Consent();
		$consent->publisherId = $publisherId;
		$consent->hostStreamName = $host->name;
		$consent->userId = $userId;
		if ($consent->retrieve()) {
			$current = array(
				'state' => $consent->state,
				'requirePrompt' => (string)$consent->requirePrompt,
				'threshold' => (float)$consent->threshold
			);
		}
	}
	Q_Response::addStylesheet('{{Games}}/css/Games/pages.css');
	Q_Response::addScript('{{Games}}/js/Games/consent.js');
	Q_Response::setScriptData('Q.Games.consent', array(
		'publisherId' => $publisherId,
		'hostStreamName' => $host->name,
		'current' => $current,
		'loggedIn' => (bool)$userId
	));
	Q_Response::setSlot('title', $host->title);
	return Q::view('Games/content/consent.php', compact('host', 'current'));
}
