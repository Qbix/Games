<?php

/**
 * Gallery of composite photos from an event or round.
 *
 * GET Games/gallery/:publisherId/:hostId
 *   ?roundStreamName=...   one round only (optional)
 *
 * No login required. This is what a shared "see all the photos" link opens,
 * and it doubles as the big-screen gallery view for the projector.
 *
 * Logged-in visitors can vote from here and tap through to individual photos.
 *
 * @module Games
 */
function Games_gallery_response_content()
{
	$publisherId = Streams::requestedPublisherId(true);

	// If a specific round is given, show that round's photos. Otherwise show
	// all photos from the host stream by walking its rounds.
	$roundStreamName = Q::ifset($_REQUEST, 'roundStreamName', '');
	$hostStreamName = Q::ifset($_REQUEST, 'hostStreamName', '');

	$photos = array();

	if ($roundStreamName) {
		$roundStream = Streams::fetchOne('', $publisherId, $roundStreamName);
		if (!$roundStream or !$roundStream->testReadLevel('content')) {
			throw new Users_Exception_NotAuthorized();
		}
		$photos = _Games_gallery_photosForRound($publisherId, $roundStreamName);
		$title = ($roundStream->title ?: 'Gallery') . ' — Photos';
		$hostStreamName = $roundStream->getAttribute('hostStreamName', $hostStreamName);
	} elseif ($hostStreamName) {
		$hostStream = Streams::fetchOne('', $publisherId, $hostStreamName);
		if (!$hostStream or !$hostStream->testReadLevel('content')) {
			throw new Users_Exception_NotAuthorized();
		}
		// Walk all rounds related to this host
		$rounds = Streams_RelatedTo::select('*')->where(array(
			'toPublisherId' => $publisherId,
			'toStreamName' => $hostStreamName,
			'type' => 'Games/rounds'
		))->orderBy('weight', false)->limit(50)->fetchDbRows();

		foreach ($rounds as $rel) {
			$roundPhotos = _Games_gallery_photosForRound(
				$publisherId, $rel->fromStreamName
			);
			$photos = array_merge($photos, $roundPhotos);
		}
		$title = ($hostStream->title ?: 'Event') . ' — Photos';
	} else {
		throw new Q_Exception_RequiredField(array('field' => 'roundStreamName or hostStreamName'));
	}

	// Sort by votes (most popular first), then by recency as tiebreaker
	usort($photos, function ($a, $b) {
		if ($b['votes'] !== $a['votes']) {
			return $b['votes'] - $a['votes'];
		}
		return $b['weight'] - $a['weight'];
	});

	// OG metadata — pick the top photo for the thumbnail if any exist
	$ogImage = '';
	if ($photos) {
		$ogImage = $photos[0]['imageUrl'];
	}
	$pageUrl = Q_Request::url();

	Q_Response::setMeta('og:type', 'article');
	Q_Response::setMeta('og:title', $title);
	Q_Response::setMeta('og:description', count($photos) . ' fantasy group photos');
	Q_Response::setMeta('og:url', $pageUrl);
	if ($ogImage) {
		Q_Response::setMeta('og:image', $ogImage);
		Q_Response::setMeta('og:image:width', '1024');
		Q_Response::setMeta('og:image:height', '1024');
		Q_Response::setMeta('twitter:card', 'summary_large_image');
		Q_Response::setMeta('twitter:image', $ogImage);
	}
	Q_Response::setMeta('twitter:title', $title);

	Q_Response::addStylesheet('{{Games}}/css/Games/gallery.css');
	Q_Response::addScript('{{Games}}/js/Games/gallery.js');

	Q_Response::setScriptData('Q.Games.gallery', array(
		'publisherId' => $publisherId,
		'roundStreamName' => $roundStreamName,
		'hostStreamName' => $hostStreamName,
		'photos' => $photos,
		'shareUrl' => $pageUrl,
		'shareTitle' => $title
	));

	return Q::view('Games/content/gallery.php', compact(
		'publisherId', 'photos', 'title', 'pageUrl'
	));
}

/**
 * Get all composite photos for one round, with vote totals.
 * @return array
 */
function _Games_gallery_photosForRound($publisherId, $roundStreamName)
{
	$relations = Streams_RelatedTo::select('*')->where(array(
		'toPublisherId' => $publisherId,
		'toStreamName' => $roundStreamName,
		'type' => 'Games/photos'
	))->orderBy('weight', false)->limit(100)->fetchDbRows();

	$photos = array();
	foreach ($relations as $rel) {
		$stream = Streams::fetchOne('', $publisherId, $rel->fromStreamName);
		if (!$stream or !$stream->testReadLevel('content')) {
			continue;
		}
		$imageUrl = $stream->iconUrl('');
		if ($imageUrl && strpos($imageUrl, '{{baseUrl}}') !== false) {
			$imageUrl = str_replace('{{baseUrl}}', Q_Request::baseUrl(), $imageUrl);
		}
		if ($imageUrl && !Q_Valid::url($imageUrl)) {
			$imageUrl = Q_Request::baseUrl() . '/' . $imageUrl;
		}

		$totalVotes = (int)Users_Total::select('value')->where(array(
			'forType' => 'Games/photo',
			'forId' => $stream->name
		))->limit(1)->fetchAll(PDO::FETCH_COLUMN, 0);
		if (is_array($totalVotes)) {
			$totalVotes = (int)Q::ifset($totalVotes, 0, 0);
		}

		$photoUrl = Q_Uri::url(array(
			'module' => 'Games',
			'action' => 'photo',
			'publisherId' => $publisherId,
			'imageStreamName' => $stream->name
		));

		$photos[] = array(
			'streamName' => $stream->name,
			'imageUrl' => $imageUrl,
			'thumbUrl' => $stream->iconUrl('400') ?: $imageUrl,
			'caption' => $stream->getAttribute('caption', ''),
			'scenarioId' => $stream->getAttribute('scenarioId', ''),
			'votes' => $totalVotes,
			'weight' => (int)$rel->weight,
			'photoUrl' => $photoUrl,
			'groupStreamName' => $stream->getAttribute('groupStreamName', '')
		);
	}
	return $photos;
}
