<?php

/**
 * Take the group photo, or start the render once faces are claimed.
 *
 * POST Games/photo
 *   publisherId, roundStreamName
 *   action = shoot | render
 *   [subpath]           for shoot: where Q/imagepicker already uploaded it
 *   [scenarioId]        for render
 *
 * `shoot` mirrors what PUT Streams/invite already does for the invite dialog:
 * Q/imagepicker uploads the file, this creates the Streams/image around it, and
 * node is asked to detect faces so Streams/groupPhoto has boxes to draw. The QR
 * for the round is then passed around and each person taps their own face.
 *
 * `render` turns the claimed faces into a Streams/task and returns it. There is
 * no polling endpoint — the phone watches the task stream.
 *
 * @module Games
 */
function Games_photo_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'roundStreamName', 'action'), true);
	$publisherId = $_REQUEST['publisherId'];
	$roundStreamName = $_REQUEST['roundStreamName'];
	$action = $_REQUEST['action'];

	$roundStream = Streams::fetchOne($userId, $publisherId, $roundStreamName, true);
	if ($roundStream->getAttribute('phase') !== 'shooting') {
		throw new Games_Exception_WrongPhase(array(
			'phase' => $roundStream->getAttribute('phase')
		));
	}

	$group = Games_Group::forUser($roundStream, $userId);
	$groupStreamName = $group ? $group->name : '';
	$photoStreamName = 'Streams/image/photo/'
		. Q_Utils::normalize($roundStreamName) . '/'
		. Q_Utils::normalize($groupStreamName ?: $userId);

	if ($action === 'shoot') {
		$quota = Users_Quota::check($userId, $roundStreamName, 'Games/photo', true);
		Q_Request::requireFields(array('subpath'), true);
		$subpath = $_REQUEST['subpath'];

		// Same shape as PUT Streams/invite's groupPhoto slot: the bytes are
		// already on disk from Q/imagepicker, and this wraps a stream around them.
		$sizes = array_keys(Q_Image::getSizes('Streams/invite/groupPhoto'));
		$photoStream = Streams::fetchOneOrCreate(
			$userId, $publisherId, $photoStreamName, array(
				'type' => 'Streams/image',
				'fields' => array(
					'title' => 'Group Photo',
					'icon' => '{{baseUrl}}/Q/uploads/Streams/' . $subpath,
					'attributes' => Q::json_encode(compact('sizes'))
				),
				'relate' => array(
					'publisherId' => $publisherId,
					'streamName' => $roundStreamName,
					'type' => 'Games/groupPhotos'
				),
				'skipAccess' => true
			)
		);

		// Ask node for face boxes. Streams/groupPhoto renders whatever
		// predictions exist and falls back to tap-and-crop when there are none,
		// so this failing costs convenience and nothing else.
		$defaultSize = Q_Config::get(
			'Q', 'images', 'Streams/invite/groupPhoto', 'defaultSize', '400'
		);
		$imagePath = implode(DS, array(
			APP_FILES_DIR, Q::app(), 'uploads', 'Streams'
		)) . DS . str_replace('/', DS, $subpath) . DS . $defaultSize . '.png';
		Games_Photo::detectFaces($photoStream, $imagePath);

		$roundStream->post($userId, array(
			'type' => 'Games/round/shot',
			'content' => '',
			'instructions' => Q::json_encode(array(
				'groupStreamName' => $groupStreamName,
				'photoStreamName' => $photoStream->name,
				'icon' => $photoStream->icon
			))
		), true);

		if (is_object($quota)) {
			$quota->used();
		}
		Q_Response::setSlot('photo', $photoStream->exportArray());
		return;
	}

	if ($action !== 'render') {
		throw new Q_Exception_BadValue(array(
			'internal' => 'action',
			'problem' => "$action is not one of shoot, render"
		));
	}

	$photoStream = Streams::fetchOne($userId, $publisherId, $photoStreamName, true);
	$faces = Games_Photo::claimedFaces($photoStream);
	$min = (int)Q_Config::get('Games', 'games', 'fantasyPhoto', 'minFaces', 2);
	if (count($faces) < $min) {
		throw new Games_Exception_BadSubmission(array(
			'reason' => "at least $min people need to tap their face first"
		));
	}

	$scenarioId = Q::ifset($_REQUEST, 'scenarioId', null);
	if (!$scenarioId) {
		$scenarioId = Games_Photo::pickScenario(
			$groupStreamName ?: $photoStreamName, count($faces)
		);
	}

	$task = Games_Photo::createTask(
		$roundStream, $photoStream, $scenarioId, $groupStreamName
	);

	if (Q_Config::get('Games', 'photo', 'mode', 'queue') === 'inline') {
		try {
			$task->setAttribute('state', 'assigned');
			$task->save();
			Games_Photo::render($task);
		} catch (Exception $e) {
			Games_Photo::failTask($task, $e->getMessage());
		}
	}

	Q_Response::setSlot('task', array(
		'publisherId' => $task->publisherId,
		'streamName' => $task->name,
		'state' => $task->getAttribute('state'),
		'items' => (int)$task->getAttribute('items', 0),
		'scenarioId' => $scenarioId
	));
}
