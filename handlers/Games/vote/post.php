<?php

/**
 * Vote on a submission.
 *
 * POST Games/vote
 *   publisherId, roundStreamName, submissionId
 *   [value=1]      the vote; for two-truths this is the guessed index
 *
 * Votes go through Users_Vote so users_total maintains the aggregate. The
 * denormalized voteCount on the submission row is a cache for the projector,
 * rewritten from users_total on every vote, never computed independently.
 *
 * @module Games
 */
function Games_vote_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(
		array('publisherId', 'roundStreamName', 'submissionId'), true
	);
	$publisherId = $_REQUEST['publisherId'];
	$roundStreamName = $_REQUEST['roundStreamName'];
	$submissionId = $_REQUEST['submissionId'];
	$value = (float)Q::ifset($_REQUEST, 'value', 1);

	$roundStream = Streams::fetchOne($userId, $publisherId, $roundStreamName, true);
	if ($roundStream->getAttribute('phase') !== 'voting') {
		throw new Games_Exception_WrongPhase(array(
			'phase' => $roundStream->getAttribute('phase')
		));
	}
	$activity = Games_Activity::forGame($roundStream->getAttribute('gameId'));

	$submission = new Games_Submission();
	$submission->publisherId = $publisherId;
	$submission->roundStreamName = $roundStreamName;
	$submission->submissionId = $submissionId;
	if (!$submission->retrieve()) {
		throw new Q_Exception_MissingRow(array(
			'table' => 'submission', 'criteria' => $submissionId
		));
	}
	if (!$activity->canVote($submission, $userId, $roundStream)) {
		// Voting for your own group is how the largest group wins, which makes
		// the game a headcount.
		throw new Users_Exception_NotAuthorized();
	}

	Users_Vote::vote(
		'Games/submission',
		array(Games_Submission::voteId($publisherId, $roundStreamName, $submissionId)),
		array($value),
		array(1),
		$user
	);

	$score = $submission->rescore($activity, $roundStream);

	// No message is posted for a vote. A room of two hundred people voting would
	// write two hundred rows nobody reads afterwards.
	//
	// The live tick on the projector is an ephemeral, and PHP cannot send one:
	// the node server registers Streams/Stream/*, Streams/Message/* and
	// Users/emitToUser, and ephemerals travel client -> observers by design. So
	// the voting client emits Games/round/tick itself once this returns, using
	// the counts in the response. If the socket is down the vote still counts
	// and the projector picks it up on its next refresh, which is the right
	// failure mode for a number on a wall.

	Q_Response::setSlot('result', array(
		'submissionId' => $submissionId,
		'voteCount' => (int)$submission->voteCount,
		'score' => $score
	));
}
