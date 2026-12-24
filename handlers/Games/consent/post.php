<?php

/**
 * Offer, amend, or withdraw permission to appear in generated photos.
 *
 * POST Games/consent
 *   publisherId, hostStreamName
 *   action = offer | amend | pause | withdraw
 *   [requirePrompt]     what a scene has to be about; empty means anything
 *   [threshold]         how well it must match, 0-1
 *   [avatarStreamName]  the approved likeness to composite
 *   [userId]            an organizer acting for someone who agreed offline
 *
 * A yes/no switch is not what anyone wants. A musician will appear in a scene
 * about music and not in one about their divorce, and requirePrompt is where
 * that distinction lives.
 *
 * @module Games
 */
function Games_consent_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(
		array('publisherId', 'hostStreamName', 'action'), true
	);
	$publisherId = $_REQUEST['publisherId'];
	$hostStreamName = $_REQUEST['hostStreamName'];
	$action = $_REQUEST['action'];

	$hostStream = Streams::fetchOne($userId, $publisherId, $hostStreamName, true);

	// An organizer can set one up for someone who agreed in person, but only
	// that person can widen it afterwards. Otherwise "consent" recorded by an
	// organizer would be a permission the organizer granted themselves.
	$subjectId = Q::ifset($_REQUEST, 'userId', $userId);
	$isSelf = ($subjectId === $userId);
	$isOrganizer = $hostStream->testAdminLevel('manage');
	if (!$isSelf and !$isOrganizer) {
		throw new Users_Exception_NotAuthorized();
	}

	$consent = new Games_Consent();
	$consent->publisherId = $publisherId;
	$consent->hostStreamName = $hostStreamName;
	$consent->userId = $subjectId;
	$exists = $consent->retrieve();

	switch ($action) {
		case 'offer':
		case 'amend':
			if ($exists and !$isSelf) {
				// Narrowing on someone's behalf is fine; loosening is not.
				$wasOpen = trim((string)$consent->requirePrompt) === '';
				$nowOpen = trim((string)Q::ifset($_REQUEST, 'requirePrompt', '')) === '';
				if (!$wasOpen and $nowOpen) {
					throw new Users_Exception_NotAuthorized();
				}
			}
			if (isset($_REQUEST['requirePrompt'])) {
				$consent->requirePrompt = trim((string)$_REQUEST['requirePrompt']);
			}
			if (isset($_REQUEST['threshold'])) {
				$consent->threshold = max(0, min(1, (float)$_REQUEST['threshold']));
			}
			if (isset($_REQUEST['avatarStreamName'])) {
				$consent->avatarStreamName = $_REQUEST['avatarStreamName'];
			}
			if (isset($_REQUEST['reviewCaptions'])) {
				$consent->reviewCaptions = empty($_REQUEST['reviewCaptions']) ? 0 : 1;
			}
			$consent->state = $isSelf ? 'active' : ($exists ? $consent->state : 'offered');
			$consent->save(true);

			// Consent to appear is not consent to be moderated by strangers, so
			// the reviewer role goes with it.
			if ($consent->reviewCaptions) {
				$hostStream->join(array(
					'userId' => $subjectId, 'subscribed' => true
				));
			}
			break;

		case 'pause':
		case 'withdraw':
			if (!$exists) {
				throw new Q_Exception_MissingRow(array(
					'table' => 'consent', 'criteria' => $subjectId
				));
			}
			// Withdrawing is always allowed by the person themselves, whoever
			// set it up. A consent you cannot revoke is not one.
			if (!$isSelf and !$isOrganizer) {
				throw new Users_Exception_NotAuthorized();
			}
			$consent->state = ($action === 'pause') ? 'paused' : 'withdrawn';
			$consent->save();
			break;

		default:
			throw new Q_Exception_BadValue(array(
				'internal' => 'action',
				'problem' => "$action is not one of offer, amend, pause, withdraw"
			));
	}

	Q_Response::setSlot('consent', array(
		'userId' => $consent->userId,
		'state' => $consent->state,
		'requirePrompt' => $consent->requirePrompt,
		'threshold' => (float)$consent->threshold,
		'reviewCaptions' => (bool)$consent->reviewCaptions,
		'conditional' => trim((string)$consent->requirePrompt) !== ''
	));
}
