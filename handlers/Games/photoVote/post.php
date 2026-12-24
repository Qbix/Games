<?php

/**
 * Vote on a composite photo (from the gallery or photo page).
 *
 * POST Games/photoVote
 *   publisherId, imageStreamName
 *   [value=1]    1 = upvote, 0 = remove vote
 *
 * Uses Users_Vote with forType "Games/photo" so Users_Total tracks aggregates.
 * No round phase check — photo voting stays open after the round closes.
 *
 * @module Games
 */
function Games_photoVote_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'imageStreamName'), true);
	$publisherId = $_REQUEST['publisherId'];
	$imageStreamName = $_REQUEST['imageStreamName'];
	$value = (float)Q::ifset($_REQUEST, 'value', 1);

	// Verify the photo stream exists and is readable
	$imageStream = Streams::fetchOne($userId, $publisherId, $imageStreamName, true);

	Users_Vote::vote(
		'Games/photo',
		array($imageStreamName),
		array($value),
		array(1),
		$user
	);

	// Read back the new total
	$totalVotes = (int)Users_Total::select('value')->where(array(
		'forType' => 'Games/photo',
		'forId' => $imageStreamName
	))->limit(1)->fetchAll(PDO::FETCH_COLUMN, 0);
	if (is_array($totalVotes)) {
		$totalVotes = (int)Q::ifset($totalVotes, 0, 0);
	}

	Q_Response::setSlot('result', array(
		'imageStreamName' => $imageStreamName,
		'totalVotes' => $totalVotes,
		'myVote' => $value
	));
}
