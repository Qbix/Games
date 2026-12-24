<?php

/**
 * Propose or rewrite the scene a group's entry will use.
 *
 * POST Games/prompt
 *   publisherId, roundStreamName
 *   prompt                      the scene, in the group's own words
 *   [scenarioHash]              use a suggested one instead of writing
 *   [celebrities]               JSON userIds the group wants in the picture
 *
 * Every prompt passes moderation before it becomes a picture, and the edit
 * budget is finite: unlimited retries against a moderator is a search for the
 * phrasing that slips through, not a game.
 *
 * @module Games
 */
function Games_prompt_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'roundStreamName'), true);
	$publisherId = $_REQUEST['publisherId'];
	$roundStreamName = $_REQUEST['roundStreamName'];

	$roundStream = Streams::fetchOne($userId, $publisherId, $roundStreamName, true);
	$phase = $roundStream->getAttribute('phase');
	if (!in_array($phase, array('grouping', 'shooting', 'submitting'), true)) {
		throw new Games_Exception_WrongPhase(array('phase' => $phase));
	}

	$group = Games_Group::forUser($roundStream, $userId);
	if (!$group) {
		throw new Games_Exception_NoGroup();
	}
	$submissionId = Games_Group::idOf($group->name);
	$members = Games_Group::members($publisherId, $group->name);

	$submission = new Games_Submission();
	$submission->publisherId = $publisherId;
	$submission->roundStreamName = $roundStreamName;
	$submission->submissionId = $submissionId;
	$submission->retrieve();

	$allowed = Games_Moderation::editsAllowed($roundStream);
	$used = (int)$submission->edits;
	if ($used >= $allowed) {
		throw new Games_Exception_NoEditsLeft(array(
			'allowed' => $allowed
		));
	}

	// A suggested scene has already been through moderation when it was written,
	// so picking one costs no edit. Writing your own does.
	$prompt = null;
	$fromSuggestion = false;
	if (!empty($_REQUEST['scenarioHash'])) {
		$scenario = new Games_Scenario();
		$scenario->hash = $_REQUEST['scenarioHash'];
		if (!$scenario->retrieve() or $scenario->state === 'rejected') {
			throw new Q_Exception_MissingRow(array(
				'table' => 'scenario', 'criteria' => 'that suggestion'
			));
		}
		$prompt = $scenario->prompt;
		$fromSuggestion = true;
	} else {
		Q_Request::requireFields(array('prompt'), true);
		$prompt = trim((string)$_REQUEST['prompt']);
	}

	$names = array();
	foreach ($members as $memberId) {
		$names[] = Streams::displayName($memberId, array(
			'short' => true, 'html' => false
		));
	}

	if (!$fromSuggestion) {
		$verdict = Games_Moderation::check($prompt, compact('names'));
		if (empty($verdict['ok'])) {
			// The edit is spent either way. Otherwise the budget does nothing —
			// a group would simply retry until something passed.
			$submission->edits = $used + 1;
			$submission->publisherId = $publisherId;
			$submission->roundStreamName = $roundStreamName;
			$submission->submissionId = $submissionId;
			$submission->gameId = $roundStream->getAttribute('gameId');
			$submission->byUserId = $userId;
			$submission->entrantType = 'group';
			$submission->entrantCount = count($members);
			$submission->state = 'draft';
			$submission->save(true);

			throw new Games_Exception_PromptRejected(array(
				'reason' => $verdict['reason'] ?: 'that would not work',
				'remaining' => max(0, $allowed - ($used + 1))
			));
		}
	}

	// Anyone the group wants in the picture has to have agreed to this picture,
	// not to pictures in general.
	$celebrities = Q::ifset($_REQUEST, 'celebrities', array());
	if (is_string($celebrities)) {
		$celebrities = Q::json_decode($celebrities, true) ?: array();
	}
	$approved = array();
	if ($celebrities) {
		$hostStreamName = $roundStream->getAttribute('hostStreamName');
		$consents = Games_Consent::active($publisherId, $hostStreamName);
		foreach ($celebrities as $celebrityId) {
			if (empty($consents[$celebrityId])) {
				throw new Games_Exception_NotConsented(array(
					'name' => Streams::displayName($celebrityId, array('short' => true))
				));
			}
			$verdict = $consents[$celebrityId]->permits($prompt);
			if (empty($verdict['allowed'])) {
				throw new Games_Exception_NotConsented(array(
					'name' => Streams::displayName($celebrityId, array('short' => true)),
					'reason' => $verdict['reason'],
					'score' => $verdict['score']
				));
			}
			$approved[] = $celebrityId;
		}
	}

	$submission->gameId = $roundStream->getAttribute('gameId');
	$submission->byUserId = $userId;
	$submission->entrantType = 'group';
	$submission->entrantCount = count($members) + count($approved);
	$submission->prizeClass = Games_Prizes::classFor($submission->entrantCount);
	$submission->edits = $fromSuggestion ? $used : $used + 1;
	$submission->content = Q::json_encode(array(
		'prompt' => $prompt,
		'celebrities' => $approved,
		'scenarioHash' => $fromSuggestion ? $_REQUEST['scenarioHash'] : null
	));
	$submission->state = 'draft';
	$submission->save(true);

	Q_Response::setSlot('prompt', array(
		'prompt' => $prompt,
		'prizeClass' => $submission->prizeClass,
		'entrantCount' => (int)$submission->entrantCount,
		'celebrities' => $approved,
		'editsUsed' => (int)$submission->edits,
		'editsLeft' => max(0, $allowed - (int)$submission->edits)
	));
}
