<?php

/**
 * Enter or withdraw from a tournament.
 *
 * POST Games/enter
 *   publisherId, streamName
 *   [entrantId]       for team tournaments, or for a director entering someone else
 *   [members]         JSON userIds, required for a team entrant
 *   [withdraw=1]      leave instead of enter
 *
 * @module Games
 */
function Games_enter_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'streamName'), true);
	$publisherId = $_REQUEST['publisherId'];
	$streamName = $_REQUEST['streamName'];

	$stream = Streams::fetchOne($userId, $publisherId, $streamName, true);
	$tournament = new Games_Tournament();
	$tournament->publisherId = $publisherId;
	$tournament->streamName = $streamName;
	if (!$tournament->retrieve()) {
		throw new Q_Exception_MissingRow(array(
			'table' => 'tournament', 'criteria' => $streamName
		));
	}

	$entrantId = Q::ifset($_REQUEST, 'entrantId', $userId);
	$isDirector = $stream->testAdminLevel('manage');
	if ($entrantId !== $userId and !$isDirector) {
		throw new Users_Exception_NotAuthorized();
	}

	$entrant = new Games_Entrant();
	$entrant->publisherId = $publisherId;
	$entrant->streamName = $streamName;
	$entrant->entrantId = $entrantId;
	$exists = $entrant->retrieve();

	if (!empty($_REQUEST['withdraw'])) {
		if (!$exists) {
			return Q_Response::setSlot('result', array('withdrawn' => false));
		}
		if ($tournament->state === 'open') {
			// Before it starts, leaving is just leaving.
			$entrant->remove();
		} else {
			// Once it's running, withdrawing is a forfeit of anything
			// outstanding — removing the row would leave dangling pairings.
			$entrant->status = 'withdrawn';
			$entrant->eliminatedRound = (int)$tournament->currentRound;
			$entrant->save();
			_Games_enter_forfeitOpen($tournament, $entrantId);
		}
		$stream->leave(array('userId' => $userId));
		return Q_Response::setSlot('result', array('withdrawn' => true));
	}

	if ($tournament->state !== 'open') {
		throw new Games_Exception_WrongPhase(array('phase' => $tournament->state));
	}
	if ($exists) {
		return Q_Response::setSlot('result', array('entered' => true, 'already' => true));
	}
	if ($tournament->entrantsMax) {
		$count = Games_Entrant::select('COUNT(1)')
			->where(compact('publisherId', 'streamName'))
			->execute()->fetchAll(PDO::FETCH_COLUMN, 0);
		if ((int)Q::ifset($count, 0, 0) >= $tournament->entrantsMax) {
			throw new Games_Exception_Full();
		}
	}

	$members = array($userId);
	if ($tournament->entrantType === 'team') {
		Q_Request::requireFields(array('members'), true);
		$members = is_array($_REQUEST['members'])
			? $_REQUEST['members']
			: Q::json_decode($_REQUEST['members'], true);
		if (!$members) {
			throw new Q_Exception_RequiredField(array('field' => 'members'));
		}
	}

	// Snapshot the rating now. Reseeding later has to reproduce the same
	// bracket, and ratings move underneath you if you read them fresh.
	$rating = (float)Q_Config::get('Games', 'balance', 'defaultRating', 1500);
	if ($tournament->gameId) {
		$ratings = Games_Rating::select('*')->where(array(
			'userId' => $members,
			'gameId' => $tournament->gameId
		))->fetchDbRows();
		if ($ratings) {
			$sum = 0.0;
			foreach ($ratings as $row) {
				$sum += (float)$row->rating;
			}
			// A team seeds on its average.
			$rating = $sum / count($ratings);
		}
	}

	$entrant->entrantType = $tournament->entrantType;
	$entrant->seed = (int)Q::ifset($_REQUEST, 'seed', 0);
	$entrant->rating = $rating;
	$entrant->status = 'entered';
	$entrant->members = Q::json_encode(array_values($members));
	$entrant->save(true);

	foreach ($members as $memberId) {
		$stream->join(array('userId' => $memberId, 'subscribed' => true));
	}

	Q_Response::setSlot('result', array(
		'entered' => true,
		'entrantId' => $entrantId,
		'rating' => $rating
	));
}

/**
 * Forfeit any pending pairings an entrant is in, then close the round if that
 * was the last one outstanding.
 */
function _Games_enter_forfeitOpen($tournament, $entrantId)
{
	$pairings = Games_Pairing::select('*')->where(array(
		'publisherId' => $tournament->publisherId,
		'streamName' => $tournament->streamName,
		'ordinal' => $tournament->currentRound,
		'result' => 'pending'
	))->fetchDbRows();

	$touched = false;
	foreach ($pairings as $p) {
		if ($p->entrantA === $entrantId) {
			$p->result = 'forfeitA';
			$p->scoreA = 0; $p->scoreB = 1;
		} else if ($p->entrantB === $entrantId) {
			$p->result = 'forfeitB';
			$p->scoreA = 1; $p->scoreB = 0;
		} else {
			continue;
		}
		$p->reportedTime = time();
		$p->save();
		$touched = true;
	}
	if ($touched and $tournament->pendingCount($tournament->currentRound) === 0) {
		$tournament->closeRound($tournament->publisherId, $tournament->currentRound);
	}
}
