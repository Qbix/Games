<?php

/**
 * Assign or rebalance teams. Only before the game starts.
 *
 * POST Games/teams
 *   publisherId, streamName
 *   [rebalance=1]                re-run the balancer over everyone
 *   [userId, team]               move one player to a team
 *
 * Manual moves are re-validated against Games/balance/maxTeamGap, so a host
 * can nudge the sides but can't stack them.
 *
 * @module Games
 */
function Games_teams_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'streamName'), true);
	$publisherId = $_REQUEST['publisherId'];
	$streamName = $_REQUEST['streamName'];

	$stream = Streams::fetchOne($userId, $publisherId, $streamName, true);
	if ($stream->getAttribute('host') !== $userId
	and !$stream->testAdminLevel('manage')) {
		throw new Users_Exception_NotAuthorized();
	}
	if ($stream->getAttribute('phase') !== 'waiting') {
		throw new Games_Exception_WrongPhase(array(
			'phase' => $stream->getAttribute('phase')
		));
	}

	$gameId = Games::gameId($stream->type);
	$config = Q_Config::expect('Games', 'games', $gameId);
	$teamConfig = Q::ifset($config, 'teams', false);
	if (!$teamConfig) {
		throw new Q_Exception_BadValue(array(
			'internal' => 'gameId',
			'problem' => "$gameId is not a team game"
		));
	}
	$count = (int)Q::ifset($teamConfig, 'count', 2);
	$userIds = Streams_Participant::getUserIds($publisherId, $streamName, 'participating');

	if (!empty($_REQUEST['rebalance'])) {
		$teams = Games::balance($userIds, $gameId, $count);
	} else {
		Q_Request::requireFields(array('userId', 'team'), true);
		$moveUserId = $_REQUEST['userId'];
		$toTeam = $_REQUEST['team'];

		$teams = $stream->getAttribute('teams', array());
		if (!$teams) {
			$teams = Games::balance($userIds, $gameId, $count);
		}
		foreach ($teams as $teamId => $members) {
			$teams[$teamId] = array_values(array_diff($members, array($moveUserId)));
		}
		if (!isset($teams[$toTeam])) {
			$teams[$toTeam] = array();
		}
		$teams[$toTeam][] = $moveUserId;

		$maxGap = (float)Q_Config::get('Games', 'balance', 'maxTeamGap', 150);
		$gap = _Games_teams_gap($teams, $gameId);
		if ($maxGap and $gap > $maxGap) {
			throw new Q_Exception_BadValue(array(
				'internal' => 'team',
				'problem' => "that would leave a rating gap of "
					. round($gap) . ", over the limit of $maxGap"
			));
		}
	}

	foreach ($teams as $teamId => $members) {
		foreach ($members as $memberId) {
			$p = $stream->participant($memberId);
			if ($p) {
				$p->setExtra('Games/team', $teamId);
				$p->save();
			}
		}
	}
	$stream->setAttribute('teams', $teams);
	$stream->changed($userId); // pre-game, so an extra Streams/changed is fine

	Q_Response::setSlot('teams', $teams);
}

/**
 * Largest average-rating difference between any two teams.
 */
function _Games_teams_gap(array $teams, $gameId)
{
	$default = (float)Q_Config::get('Games', 'balance', 'defaultRating', 1500);
	$all = array();
	foreach ($teams as $members) {
		$all = array_merge($all, $members);
	}
	$ratings = array();
	if ($all) {
		$rows = Games_Rating::select('*')->where(array(
			'userId' => $all, 'gameId' => $gameId
		))->fetchDbRows();
		foreach ($rows as $row) {
			$ratings[$row->userId] = (float)$row->rating;
		}
	}
	$averages = array();
	foreach ($teams as $teamId => $members) {
		if (!$members) {
			continue;
		}
		$sum = 0.0;
		foreach ($members as $memberId) {
			$sum += isset($ratings[$memberId]) ? $ratings[$memberId] : $default;
		}
		$averages[] = $sum / count($members);
	}
	return $averages ? max($averages) - min($averages) : 0.0;
}
