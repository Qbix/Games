<?php

/**
 * Cast a weighted judge score on an entrant in the current stage.
 *
 * POST Games/judge
 *   publisherId, streamName
 *   entrantId
 *   value                        the score, 0..1 by default
 *   [ordinal]                    defaults to the current round
 *
 * Weight comes from pledges delegated to this judge, so a judge with no
 * delegated weight can't vote. Votes go through Users_Vote, which maintains
 * Users_Total on save — the aggregate is never computed here.
 *
 * @module Games
 */
function Games_judge_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'streamName', 'entrantId', 'value'), true);
	$publisherId = $_REQUEST['publisherId'];
	$streamName = $_REQUEST['streamName'];
	$entrantId = $_REQUEST['entrantId'];
	$value = (float)$_REQUEST['value'];

	$stream = Streams::fetchOne($userId, $publisherId, $streamName, true);
	$tournament = new Games_Tournament();
	$tournament->publisherId = $publisherId;
	$tournament->streamName = $streamName;
	if (!$tournament->retrieve()) {
		throw new Q_Exception_MissingRow(array(
			'table' => 'tournament', 'criteria' => $streamName
		));
	}

	$ordinal = (int)Q::ifset($_REQUEST, 'ordinal', $tournament->currentRound);
	$round = new Games_TournamentRound();
	$round->publisherId = $publisherId;
	$round->streamName = $streamName;
	$round->ordinal = $ordinal;
	if (!$round->retrieve()) {
		throw new Q_Exception_MissingRow(array(
			'table' => 'round', 'criteria' => "ordinal $ordinal"
		));
	}
	if ($round->state !== 'judging') {
		throw new Games_Exception_WrongPhase(array('phase' => $round->state));
	}

	// A judge holds only what pledgers delegated to them. Undelegated weight
	// does not vote, and a judge with none is a spectator.
	$weight = Games_Tournament_Format_Judged::judgeWeight(
		$publisherId, $streamName, $userId
	);
	if ($weight <= 0) {
		throw new Users_Exception_NotAuthorized();
	}

	$range = Q_Config::get('Games', 'tournament', 'judging', 'range', array(0, 1));
	if ($value < $range[0] or $value > $range[1]) {
		throw new Q_Exception_BadValue(array(
			'internal' => 'value',
			'problem' => "score must be between {$range[0]} and {$range[1]}"
		));
	}

	// A judge cannot score their own entry, or one whose roster they're on.
	if ($entrantId === $userId
	or in_array($userId, $tournament->membersOf($entrantId), true)) {
		throw new Users_Exception_NotAuthorized();
	}

	$forId = Games_Tournament::voteId($publisherId, $streamName, $ordinal, $entrantId);
	Users_Vote::vote(
		'Games/entrant',
		array($forId),
		array($value),
		array($weight),
		$user
	);

	// Post the fact of the vote, not its value. Judges seeing each other's
	// scores mid-stage is how a contest turns into a coordination game, which
	// is the failure mode the revoke window exists to punish.
	$stream->post($userId, array(
		'type' => 'Games/tournament/judged',
		'content' => '',
		'instructions' => Q::json_encode(array(
			'ordinal' => $ordinal,
			'entrantId' => $entrantId,
			'weight' => $weight
		))
	), true);

	Q_Response::setSlot('result', array(
		'entrantId' => $entrantId,
		'weight' => $weight
	));
}
