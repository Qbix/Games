<?php

/**
 * Submit an entry to an activity round.
 *
 * POST Games/submit
 *   publisherId, roundStreamName
 *   content                JSON, shape decided by the game's validate()
 *   [asGroup=1]            submit on behalf of your group rather than yourself
 *
 * @module Games
 */
function Games_submit_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'roundStreamName', 'content'), true);
	$publisherId = $_REQUEST['publisherId'];
	$roundStreamName = $_REQUEST['roundStreamName'];

	$roundStream = Streams::fetchOne($userId, $publisherId, $roundStreamName, true);
	$gameId = $roundStream->getAttribute('gameId');
	$activity = Games_Activity::forGame($gameId);

	if ($roundStream->getAttribute('phase') !== 'submitting') {
		throw new Games_Exception_WrongPhase(array(
			'phase' => $roundStream->getAttribute('phase')
		));
	}

	// Rate limit before doing any work. A quota checked after the expensive part
	// is a quota on the response, not on the load.
	// check() begins a transaction on the users connection. Which connections share
	// a PDO depends on the DSNs, so everything written below can roll back with it
	// unless used() runs, and used() is what records the usage and commits.
	$quota = Users_Quota::check($userId, $roundStreamName, 'Games/submit', true);

	$entrantType = 'user';
	$entrantCount = 1;
	$submissionId = $userId;
	if (!empty($_REQUEST['asGroup'])) {
		$hostStream = _Games_submit_eventOf($userId, $roundStream);
		$group = Games_Group::forUser($roundStream, $userId);
		if (!$group) {
			throw new Games_Exception_NoGroup();
		}
		$entrantType = 'group';
		$entrantCount = max(1, count(Games_Group::members($publisherId, $group->name)));
		$submissionId = Games_Group::idOf($group->name);
	}

	$content = is_array($_REQUEST['content'])
		? $_REQUEST['content']
		: Q::json_decode($_REQUEST['content'], true);
	$content = $activity->validate($content, $roundStream, $submissionId);

	$submission = new Games_Submission();
	$submission->publisherId = $publisherId;
	$submission->roundStreamName = $roundStreamName;
	$submission->submissionId = $submissionId;
	$exists = $submission->retrieve();

	if ($exists and !$activity->allowsResubmit()) {
		throw new Games_Exception_AlreadySubmitted();
	}

	$submission->gameId = $gameId;
	$submission->byUserId = $userId;
	$submission->entrantType = $entrantType;
	// The size of the group when it submitted, which the prize class is read
	// from at scoring time. Without these a three-person group competes as a solo.
	$submission->entrantCount = $entrantCount;
	$submission->prizeClass = Games_Prizes::classFor($entrantCount);
	$submission->content = Q::json_encode($content);
	$submission->streamName = Q::ifset($_REQUEST, 'streamName', '');
	$submission->state = 'submitted';
	$submission->save(true);
	// A row that was just inserted only holds the fields set on it, and the
	// export reads the defaults too (voteCount, score, insertedTime).
	$saved = new Games_Submission();
	$saved->publisherId = $publisherId;
	$saved->roundStreamName = $roundStreamName;
	$saved->submissionId = $submissionId;
	if ($saved->retrieve()) {
		$submission = $saved;
	}

	// Wire the caption onto the composite Streams/image so the photo page's
	// OG metadata has something to show. The submission stores caption in
	// content.text; the composite stream is content.imageStreamName.
	$imageStreamName = Q::ifset($content, 'imageStreamName', '');
	if ($imageStreamName) {
		$captionText = trim((string)Q::ifset($content, 'text', ''));
		if ($captionText !== '') {
			$image = Streams::fetchOne(null, $publisherId, $imageStreamName);
			if ($image) {
				$image->setAttribute('caption', $captionText);
				$image->save();
			}
		}
	}

	// Counts and who, never the content. The projector shows "group 4 is in"
	// during the submitting phase; showing what they wrote is what makes
	// everyone converge on the first joke.
	$roundStream->post($userId, array(
		'type' => 'Games/round/submitted',
		'content' => '',
		'instructions' => Q::json_encode(array(
			'submissionId' => $submissionId,
			'entrantType' => $entrantType,
			'total' => _Games_submit_count($publisherId, $roundStreamName)
		))
	), true);

	if (is_object($quota)) {
		$quota->used();
	}

	Q_Response::setSlot('submission', $submission->exportArray(array(
		'asUserId' => $userId,
		'revealed' => $activity->revealsEarly()
	)));
}

function _Games_submit_eventOf($userId, $roundStream)
{
	$hostStreamName = $roundStream->getAttribute('hostStreamName');
	if (!$hostStreamName) {
		throw new Q_Exception_MissingRow(array(
			'table' => 'event', 'criteria' => $roundStream->name
		));
	}
	return Streams::fetchOne(
		$userId, $roundStream->publisherId, $hostStreamName, true
	);
}

function _Games_submit_count($publisherId, $roundStreamName)
{
	$rows = Games_Submission::select('COUNT(1)')->where(array(
		'publisherId' => $publisherId,
		'roundStreamName' => $roundStreamName,
		'state' => array('submitted', 'approved')
	))->execute()->fetchAll(PDO::FETCH_COLUMN, 0);
	return (int)Q::ifset($rows, 0, 0);
}
