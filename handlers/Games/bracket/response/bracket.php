<?php

/**
 * The bracket, as data.
 *
 * GET Games/bracket?publisherId=&streamName=   slot: bracket
 *
 * Rounds of pairings with names and scores resolved, which is the shape every
 * format produces — Swiss and round robin come out as a grid rather than a tree,
 * because that is what they are.
 *
 * @module Games
 */
function Games_bracket_response_bracket()
{
	$user = Users::loggedInUser(false);
	$userId = $user ? $user->id : '';

	Q_Request::requireFields(array('publisherId', 'streamName'), true);
	$publisherId = $_REQUEST['publisherId'];
	$streamName = $_REQUEST['streamName'];

	// A projector has no session, so this reads at whatever level the stream
	// allows anonymously rather than requiring a login.
	$stream = Streams::fetchOne($userId, $publisherId, $streamName, true);
	if (!$stream->testReadLevel('content')) {
		throw new Users_Exception_NotAuthorized();
	}

	$tournament = new Games_Tournament();
	$tournament->publisherId = $publisherId;
	$tournament->streamName = $streamName;
	if (!$tournament->retrieve()) {
		throw new Q_Exception_MissingRow(array(
			'table' => 'tournament', 'criteria' => $streamName
		));
	}

	$entrants = $tournament->entrants();
	$names = array();
	$seeds = array();
	$scores = array();
	foreach ($entrants as $id => $entrant) {
		$names[$id] = $tournament->entrantType === 'user'
			? Streams::displayName($id, array('short' => true, 'html' => false))
			: $id;
		$seeds[$id] = (int)$entrant->seed;
		$scores[$id] = rtrim(rtrim(number_format((float)$entrant->score, 1), '0'), '.');
	}

	$pairings = Games_Pairing::select('*')->where(compact('publisherId')
		+ array('streamName' => $streamName))
		->orderBy('ordinal')->fetchDbRows();

	$byRound = array();
	foreach ($pairings as $p) {
		$byRound[(int)$p->ordinal][(int)$p->slot] = $p;
	}
	ksort($byRound);

	$rounds = array();
	foreach ($byRound as $ordinal => $slots) {
		ksort($slots);
		$round = new Games_TournamentRound();
		$round->publisherId = $publisherId;
		$round->streamName = $streamName;
		$round->ordinal = $ordinal;
		$round->retrieve();

		$list = array();
		foreach ($slots as $p) {
			$list[] = array(
				'slot' => (int)$p->slot,
				'bracket' => $p->bracket,
				'bye' => !$p->entrantB,
				'result' => $p->result,
				'a' => _Games_bracket_side($p->entrantA, $names, $seeds, $scores),
				'b' => _Games_bracket_side($p->entrantB, $names, $seeds, $scores)
			);
		}
		$rounds[] = array(
			'ordinal' => $ordinal,
			'title' => $round->title ?: $tournament->roundTitle($ordinal, 0),
			'state' => $round->state ?: 'pending',
			'pairings' => $list
		);
	}

	return array(
		'format' => $tournament->format,
		'gameId' => $tournament->gameId,
		'state' => $tournament->state,
		'currentRound' => (int)$tournament->currentRound,
		'roundCount' => (int)$tournament->roundCount,
		'rounds' => $rounds
	);
}

function _Games_bracket_side($entrantId, $names, $seeds, $scores)
{
	if (!$entrantId) {
		return array('id' => '', 'name' => '', 'seed' => '', 'score' => '');
	}
	return array(
		'id' => $entrantId,
		'name' => Q::ifset($names, $entrantId, $entrantId),
		'seed' => Q::ifset($seeds, $entrantId, ''),
		'score' => Q::ifset($scores, $entrantId, '')
	);
}
