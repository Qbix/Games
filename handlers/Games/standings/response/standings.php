<?php

/**
 * Standings for a host, with trajectory.
 *
 * GET Games/standings?publisherId=&hostStreamName=[&seriesId=]  slot: standings
 *
 * Rank alone brings nobody back. "Fourth today, third last time" does, and that
 * is why games_standing keeps a row per entrant per event rather than only a
 * running total — the previous rank is one indexed read instead of a scan.
 *
 * @module Games
 */
function Games_standings_response_standings()
{
	$user = Users::loggedInUser(false);
	$userId = $user ? $user->id : '';

	Q_Request::requireFields(array('publisherId'), true);
	$publisherId = $_REQUEST['publisherId'];
	$hostStreamName = Q::ifset($_REQUEST, 'hostStreamName', null);
	$seriesId = (string)Q::ifset($_REQUEST, 'seriesId', '');
	$limit = min(100, (int)Q::ifset($_REQUEST, 'limit', 25));

	if ($hostStreamName) {
		$host = Streams::fetchOne($userId, $publisherId, $hostStreamName, true);
		if (!$host->testReadLevel('content')) {
			throw new Users_Exception_NotAuthorized();
		}
		$seriesId = (string)$host->getAttribute('seriesId', $seriesId);
	}

	$criteria = compact('publisherId', 'seriesId');
	if ($hostStreamName) {
		$criteria['hostStreamName'] = $hostStreamName;
	}

	$rows = Games_Standing::select('*')
		->where($criteria)
		->orderBy('points', false)
		->limit($limit)
		->fetchDbRows();

	// Where each of them stood at the previous event in the series. One query
	// for everyone rather than one per row.
	$previous = array();
	if ($seriesId and $rows) {
		$ids = array();
		foreach ($rows as $r) {
			$ids[] = $r->entrantId;
		}
		$history = Games_Standing::select('*')->where(array(
			'publisherId' => $publisherId,
			'seriesId' => $seriesId,
			'entrantId' => $ids
		))->orderBy('endedTime', false)->fetchDbRows();
		foreach ($history as $h) {
			if ($hostStreamName and $h->hostStreamName === $hostStreamName) {
				continue; // that's the current one
			}
			if (!isset($previous[$h->entrantId])) {
				$previous[$h->entrantId] = (int)$h->rank;
			}
		}
	}

	$standings = array();
	foreach ($rows as $i => $r) {
		$was = Q::ifset($previous, $r->entrantId, null);
		$standings[] = array(
			'rank' => $i + 1,
			'entrantId' => $r->entrantId,
			'name' => $r->entrantType === 'user'
				? Streams::displayName($r->entrantId, array('short' => true, 'html' => false))
				: $r->entrantId,
			'points' => (float)$r->points,
			'previousRank' => $was,
			// Positive means they moved up, which is the direction people care
			// about and the opposite of the raw rank arithmetic.
			'change' => $was ? ($was - ($i + 1)) : null
		);
	}

	return array(
		'seriesId' => $seriesId,
		'hostStreamName' => $hostStreamName,
		'standings' => $standings
	);
}
