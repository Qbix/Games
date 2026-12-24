<?php

/**
 * Enhance a claimed face crop as a profile picture.
 *
 * POST Games/enhance
 *   publisherId, photoStreamName
 *   action = enhance | setAvatar
 *
 * `enhance` runs the face crop through AI_Image::promptFace() to produce a
 * cleaned-up, background-removed headshot. Returns the enhanced image's stream
 * info so the client can preview it.
 *
 * `setAvatar` takes an already-enhanced image and sets it as the user's icon.
 *
 * Uses AI_Image::promptFace() which is the same prompt the cutout pipeline uses,
 * but applied to a single face crop. If AI is unavailable, returns the face crop
 * unchanged with a flag indicating no enhancement was applied.
 *
 * @module Games
 */
function Games_enhance_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'action'), true);
	$publisherId = $_REQUEST['publisherId'];
	$action = $_REQUEST['action'];

	if ($action === 'enhance') {
		Q_Request::requireFields(array('photoStreamName'), true);
		$photoStreamName = $_REQUEST['photoStreamName'];

		// Find the user's claimed face on this group photo
		$photoStream = Streams::fetchOne($userId, $publisherId, $photoStreamName, true);
		$faces = Games_Photo::claimedFaces($photoStream);
		if (empty($faces[$userId])) {
			throw new Games_Exception_BadSubmission(array(
				'reason' => "you have not claimed a face on this photo"
			));
		}
		$faceStream = $faces[$userId];
		$faceData = Games_Photo::faceData($faceStream);
		if (!$faceData) {
			throw new Games_Exception_BadSubmission(array(
				'reason' => 'could not read your face crop'
			));
		}

		// Run through AI_Image::promptFace() if AI is available
		$enhanced = $faceData;
		$aiApplied = false;
		if (Games_Photo::aiAvailable()) {
			try {
				$enhanced = Games_Photo::cutout($faceData);
				$aiApplied = true;
			} catch (Exception $e) {
				// AI failed — return the original crop
				Q::log("Games/enhance: AI failed for $userId: " . $e->getMessage());
			}
		}

		// Save the enhanced version as a Streams/image so the client can preview it
		$enhancedStream = Streams::create($userId, $userId, 'Streams/image', array(
			'title' => 'Enhanced profile photo',
			'attributes' => Q::json_encode(array(
				'sourcePhotoStreamName' => $photoStreamName,
				'aiApplied' => $aiApplied
			))
		));

		$subpath = Q_Utils::splitId($userId, 3, '/')
			. '/' . $enhancedStream->name . '/icon/' . time();
		$sizes = Q_Config::get('Games', 'photo', 'sizes', array('', '1000x', '400'));
		$save = array();
		foreach ($sizes as $size) {
			$save[$size] = $size;
		}
		Q_Image::save(array(
			'data' => $enhanced,
			'path' => 'Q/uploads/Streams',
			'subpath' => $subpath,
			'save' => $save,
			'skipAccess' => true
		));
		$iconUrl = Q_Request::baseUrl() . '/Q/uploads/Streams/' . $subpath . '/';
		$enhancedStream->icon = $iconUrl;
		$enhancedStream->save();

		Q_Response::setSlot('enhanced', array(
			'streamName' => $enhancedStream->name,
			'iconUrl' => $enhancedStream->iconUrl('400'),
			'aiApplied' => $aiApplied
		));
		return;
	}

	if ($action === 'setAvatar') {
		Q_Request::requireFields(array('imageStreamName'), true);
		$imageStreamName = $_REQUEST['imageStreamName'];

		// Verify the stream belongs to this user
		$enhancedStream = Streams::fetchOne($userId, $userId, $imageStreamName, true);

		// Read the full-size image
		$imageData = Games_Photo::imageData($enhancedStream, '');
		if (!$imageData) {
			$imageData = Games_Photo::imageData($enhancedStream, '1000x');
		}
		if (!$imageData) {
			throw new Games_Exception_BadSubmission(array(
				'reason' => 'could not read the enhanced image'
			));
		}

		// Set as user icon using Q_Image::save in the user's icon path
		$ts = time();
		$subpath = Q_Utils::splitId($userId, 3, '/') . '/icon/' . $ts;
		$sizes = Q_Image::getSizes('Users/icon');
		$save = array();
		foreach ($sizes as $size => $dims) {
			$save[$size] = $size;
		}
		$result = Q_Image::save(array(
			'data' => $imageData,
			'path' => 'Q/uploads/Users',
			'subpath' => $subpath,
			'save' => $save,
			'skipAccess' => true
		));

		if (!empty($result)) {
			$url = $result[''];
			$user->icon = Q_Valid::url($url) ? $url : '{{baseUrl}}/' . $url;
			$user->save();
		}

		Q_Response::setSlot('set', true);
		return;
	}

	throw new Q_Exception_BadValue(array(
		'internal' => 'action',
		'problem' => "$action is not one of enhance, setAvatar"
	));
}
