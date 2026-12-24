<?php

/**
 * Claim your own face on a group photo.
 *
 * POST Games/face
 *   publisherId, photoStreamName
 *   data                base64 crop, from Streams/groupPhoto's onChoose
 *   [box]               JSON bounding box, so it can be redrawn later
 *
 * This is the gesture the invite flow already uses for picking a profile icon,
 * pointed at a game instead. The QR for the round goes around the huddle, each
 * person opens it, taps their own face, and that crop becomes theirs.
 *
 * Attribution is the whole reason this endpoint exists rather than one phone
 * cropping everybody. A composite assembled from anonymous squares knows nothing
 * about whose face is whose.
 *
 * @module Games
 */
function Games_face_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'photoStreamName', 'data'), true);
	$publisherId = $_REQUEST['publisherId'];
	$photoStreamName = $_REQUEST['photoStreamName'];

	$photoStream = Streams::fetchOne($userId, $publisherId, $photoStreamName, true);

	$data = (string)$_REQUEST['data'];
	if (strpos($data, 'base64,') !== false) {
		$data = substr($data, strpos($data, 'base64,') + 7);
	}
	$binary = base64_decode($data, true);
	$maxBytes = (int)Q_Config::get('Games', 'photo', 'maxFaceBytes', 8388608);
	// Decode it before trusting it. An upload field is where people put things
	// that are not images, and GD is a worse place to find that out than here.
	if ($binary === false or strlen($binary) > $maxBytes
	or !@imagecreatefromstring($binary)) {
		throw new Games_Exception_BadSubmission(array(
			'reason' => 'that does not look like an image'
		));
	}

	$box = Q::ifset($_REQUEST, 'box', null);
	if (is_string($box)) {
		$box = Q::json_decode($box, true);
	}

	$face = Games_Photo::claimFace($photoStream, $userId, $binary, $box);

	// Everyone else watching the photo sees the count go up, which is how a
	// huddle knows whether to keep passing the phone.
	$photoStream->post($userId, array(
		'type' => 'Games/photo/claimed',
		'content' => '',
		'instructions' => Q::json_encode(array(
			'userId' => $userId,
			'claimed' => count(Games_Photo::claimedFaces($photoStream))
		))
	), true);

	Q_Response::setSlot('face', array(
		'publisherId' => $face->publisherId,
		'streamName' => $face->name,
		'icon' => $face->icon
	));
}
