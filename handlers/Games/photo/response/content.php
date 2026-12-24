<?php

/**
 * Public page for one composite photo.
 *
 * GET Games/photo/:publisherId/:roundId?imageStreamName=...
 *
 * This is what link previews resolve to. OG metadata carries the composite as
 * og:image and the caption as og:title, so WhatsApp / Telegram / iMessage show a
 * thumbnail and text before anyone taps. No login required — the composite
 * stream is publicly readable.
 *
 * Logged-in visitors can vote from here.
 *
 * @module Games
 */
function Games_photo_response_content()
{
	$publisherId = Streams::requestedPublisherId(true);

	// The photo itself: a Streams/image stream related to the round via
	// Games/photos. Fetch as anonymous so this page works without login.
	Q_Request::requireFields(array('imageStreamName'), true);
	$imageStreamName = $_REQUEST['imageStreamName'];
	$imageStream = Streams::fetchOne('', $publisherId, $imageStreamName);
	if (!$imageStream or !$imageStream->testReadLevel('content')) {
		throw new Users_Exception_NotAuthorized();
	}

	$caption = $imageStream->getAttribute('caption', '');
	$scenarioId = $imageStream->getAttribute('scenarioId', '');
	$scenario = $scenarioId
		? Q_Config::get('Games', 'games', 'fantasyPhoto', 'scenarios', $scenarioId, array())
		: array();
	$scenarioTitle = Q::ifset($scenario, 'title', '');

	// The image URL: full size for OG, because WhatsApp / Telegram crop
	// aggressively from a small source.
	$imageUrl = $imageStream->iconUrl('');
	if ($imageUrl && strpos($imageUrl, '{{baseUrl}}') !== false) {
		$imageUrl = str_replace('{{baseUrl}}', Q_Request::baseUrl(), $imageUrl);
	}
	if ($imageUrl && !Q_Valid::url($imageUrl)) {
		$imageUrl = Q_Request::baseUrl() . '/' . $imageUrl;
	}

	// OG metadata — everything a link preview needs
	$title = $caption ?: ($scenarioTitle ?: 'Fantasy Group Photo');
	$pageUrl = Q_Request::url();
	$roundStreamName = $imageStream->getAttribute('roundStreamName', '');
	$hostStream = null;
	if ($roundStreamName) {
		$roundStream = Streams::fetchOne('', $publisherId, $roundStreamName);
		if ($roundStream) {
			$hostStreamName = $roundStream->getAttribute('hostStreamName', '');
			if ($hostStreamName) {
				$hostStream = Streams::fetchOne('', $publisherId, $hostStreamName);
			}
		}
	}
	$description = $hostStream
		? $hostStream->title . ' — Fantasy Group Photo'
		: 'Fantasy Group Photo';

	Q_Response::setMeta('og:type', 'article');
	Q_Response::setMeta('og:title', $title);
	Q_Response::setMeta('og:description', $description);
	Q_Response::setMeta('og:url', $pageUrl);
	if ($imageUrl) {
		Q_Response::setMeta('og:image', $imageUrl);
		Q_Response::setMeta('og:image:width', '1024');
		Q_Response::setMeta('og:image:height', '1024');
		Q_Response::setMeta('twitter:card', 'summary_large_image');
		Q_Response::setMeta('twitter:image', $imageUrl);
	}
	Q_Response::setMeta('twitter:title', $title);
	Q_Response::setMeta('twitter:description', $description);

	// Vote data for logged-in visitors
	$userId = Users::loggedInUser() ? Users::loggedInUser()->id : '';
	$voteUp = 0;
	if ($userId) {
		$vote = Users_Vote::select('*')->where(array(
			'userId' => $userId,
			'forType' => 'Games/photo',
			'forId' => $imageStream->name
		))->limit(1)->fetchDbRow();
		$voteUp = $vote ? (int)$vote->value : 0;
	}
	$totalVotes = (int)Users_Total::select('value')->where(array(
		'forType' => 'Games/photo',
		'forId' => $imageStream->name
	))->limit(1)->fetchAll(PDO::FETCH_COLUMN, 0);
	if (is_array($totalVotes)) {
		$totalVotes = (int)Q::ifset($totalVotes, 0, 0);
	}

	// Gallery link: all photos from this round
	$galleryUrl = '';
	if ($roundStreamName) {
		$galleryUrl = Q_Uri::url(array(
			'module' => 'Games',
			'action' => 'gallery',
			'publisherId' => $publisherId,
			'roundStreamName' => $roundStreamName
		));
	}

	Q_Response::addStylesheet('{{Games}}/css/Games/photo.css');
	Q_Response::addScript('{{Games}}/js/Games/photo.js');

	Q_Response::setScriptData('Q.Games.photo', array(
		'publisherId' => $publisherId,
		'imageStreamName' => $imageStreamName,
		'imageUrl' => $imageUrl,
		'caption' => $caption,
		'scenarioTitle' => $scenarioTitle,
		'totalVotes' => $totalVotes,
		'myVote' => $voteUp,
		'galleryUrl' => $galleryUrl,
		'shareUrl' => $pageUrl,
		'shareTitle' => $title,
		'shareText' => $description
	));

	$imageStream->addPreloaded($userId ?: '');

	return Q::view('Games/content/photo.php', compact(
		'imageStream', 'imageUrl', 'caption', 'scenarioTitle',
		'totalVotes', 'voteUp', 'galleryUrl', 'pageUrl'
	));
}
