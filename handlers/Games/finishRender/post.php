<?php

/**
 * Receive a finished composite from the node worker.
 *
 * Called over Q/method from scripts/Games/render.js rather than having node
 * write streams itself — Q_Image::save, the icon sizes, the relation and the
 * Games/round/photo message all already exist in PHP, and duplicating them in
 * JavaScript is how the two drift apart.
 *
 * @module Games
 */
function Games_finishRender_post()
{
	// Internal only: node reaches this through Q/method, which is not exposed to
	// browsers. Anything arriving from a session is refused.
	if (Q_Request::isAjax() or Users::loggedInUser(false)) {
		throw new Users_Exception_NotAuthorized();
	}
	Q_Request::requireFields(
		array('publisherId', 'taskStreamName', 'data'), true
	);
	$data = base64_decode($_REQUEST['data'], true);
	if ($data === false or !@imagecreatefromstring($data)) {
		throw new Games_Exception_BadSubmission(array(
			'reason' => 'the worker sent something that is not an image'
		));
	}

	$stream = Games_Photo::finishFromNode(
		$_REQUEST['publisherId'], $_REQUEST['taskStreamName'], $data
	);

	Q_Response::setSlot('result', array('imageStreamName' => $stream->name));
}
