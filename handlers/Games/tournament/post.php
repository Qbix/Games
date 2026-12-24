<?php

/**
 * Tournament actions: create, enter, start, withdraw.
 *
 * POST Games/tournament
 *   action = create | enter | start | withdraw
 *   format                       singleElimination, doubleElimination, roundRobin, swiss, judged
 *   [gameId]                     omit for a judged contest with no game to play
 *   [title]
 *   [entrantType=user]           user or team
 *   [roundCount]                 required for judged; derived otherwise
 *   [entrantsMax]
 *   [prizes]                     JSON, placement => credits
 *   [windows]                    JSON, seconds for playing/judging/revoking (judged only)
 *   [hostPublisherId] [hostStreamName]  relate the bracket to a stream the app
 *                                      already has, so it shows up in context
 *   [appId] [contract] [contestId]     optionally mirror a ContestContract
 *
 * @module Games
 */
function Games_tournament_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	$action = Q::ifset($_REQUEST, 'action', 'create');

	switch ($action) {

	case 'create':
		return _Games_tournament_create($userId);

	case 'enter':
		return _Games_tournament_enter($userId);

	case 'start':
		Q_Request::requireFields(array('publisherId', 'streamName'), true);
		$stream = Streams::fetchOne(
			$userId, $_REQUEST['publisherId'], $_REQUEST['streamName'], true
		);
		if (!$stream->testAdminLevel('manage')) {
			throw new Users_Exception_NotAuthorized();
		}
		$tournament = new Games_Tournament();
		$tournament->publisherId = $stream->publisherId;
		$tournament->streamName = $stream->name;
		if (!$tournament->retrieve()) {
			throw new Q_Exception_MissingRow(array(
				'table' => 'tournament', 'criteria' => $stream->name
			));
		}
		$round = $tournament->start($userId);
		Q_Response::setSlot('result', array(
			'state' => 'running',
			'roundCount' => (int)$tournament->roundCount,
			'round' => array(
				'ordinal' => (int)$round->ordinal,
				'title' => $round->title,
				'state' => $round->state
			)
		));
		return;

	case 'withdraw':
		Q_Request::requireFields(array('publisherId', 'streamName'), true);
		$tournament = new Games_Tournament();
		$tournament->publisherId = $_REQUEST['publisherId'];
		$tournament->streamName = $_REQUEST['streamName'];
		if (!$tournament->retrieve()) {
			throw new Q_Exception_MissingRow(array(
				'table' => 'tournament', 'criteria' => $_REQUEST['streamName']
			));
		}
		if ($tournament->state !== 'open') {
			throw new Games_Exception_WrongPhase(array('phase' => $tournament->state));
		}
		$entrant = new Games_Entrant();
		$entrant->publisherId = $tournament->publisherId;
		$entrant->streamName = $tournament->streamName;
		$entrant->entrantId = $userId;
		if (!$entrant->retrieve() or $entrant->status !== 'entered') {
			throw new Q_Exception_MissingRow(array(
				'table' => 'entrant', 'criteria' => 'your entry'
			));
		}
		$entrant->status = 'withdrawn';
		$entrant->save();
		Q_Response::setSlot('result', array('status' => 'withdrawn'));
		return;

	default:
		throw new Q_Exception_BadValue(array(
			'internal' => 'action',
			'problem' => "$action is not one of create, enter, start, withdraw"
		));
	}
}

/**
 * Create a new tournament.
 */
function _Games_tournament_create($userId)
{
	Q_Request::requireFields(array('format'), true);
	$format = $_REQUEST['format'];
	$formats = Q_Config::get('Games', 'tournament', 'formats', array());
	if (empty($formats[$format])) {
		throw new Q_Exception_BadValue(array(
			'internal' => 'format',
			'problem' => "$format is not a registered tournament format"
		));
	}

	$gameId = Q::ifset($_REQUEST, 'gameId', '');
	if ($gameId and !Q_Config::get('Games', 'games', $gameId, null)) {
		throw new Games_Exception_NoSuchGame(compact('gameId'));
	}
	$judged = !empty($formats[$format]['judged']);
	if (!$gameId and !$judged) {
		throw new Q_Exception_RequiredField(array('field' => 'gameId'));
	}

	$roundCount = (int)Q::ifset($_REQUEST, 'roundCount', 0);
	if ($judged and !$roundCount) {
		// A contest has as many stages as its organizer says. Nothing in the
		// entrant count implies it, so there's no sensible default to fall back on.
		throw new Q_Exception_RequiredField(array('field' => 'roundCount'));
	}

	$type = $gameId
		? "Games/tournament/$gameId"
		: 'Games/tournament';
	$stream = Streams::create($userId, $userId, $type, array_merge(Games::levels('Games/tournament'), array(
		'title' => Q::ifset($_REQUEST, 'title', 'Tournament'),
		'content' => Q::ifset($_REQUEST, 'content', ''),
		'attributes' => Q::json_encode(array(
			'format' => $format,
			'gameId' => $gameId,
			'state' => 'open'
		))
	)));

	// Relate to whatever the app is already showing the user, if anything. The
	// type is not checked — a bracket belongs under a league stream, a
	// community, or a Calendars/event just as readily as under nothing.
	$hostStreamName = Q::ifset($_REQUEST, 'hostStreamName', null);
	if ($hostStreamName) {
		$hostPublisherId = Q::ifset(
			$_REQUEST, 'hostPublisherId', Users::communityId()
		);
		Streams::relate(
			$userId, $hostPublisherId, $hostStreamName,
			'Games/tournaments', $stream->publisherId, $stream->name,
			array('weight' => time())
		);
	}

	$tournament = new Games_Tournament();
	$tournament->publisherId = $stream->publisherId;
	$tournament->streamName = $stream->name;
	$tournament->gameId = $gameId;
	$tournament->format = $format;
	$tournament->entrantType = Q::ifset($_REQUEST, 'entrantType', 'user');
	$tournament->state = 'open';
	$tournament->currentRound = 0;
	$tournament->roundCount = $roundCount;
	$tournament->entrantsMax = (int)Q::ifset($_REQUEST, 'entrantsMax', 0);
	// Optional. Without these the contest runs entirely on credits and Streams.
	$tournament->appId = Q::ifset($_REQUEST, 'appId', null);
	$tournament->contract = Q::ifset($_REQUEST, 'contract', null);
	$tournament->contestId = Q::ifset($_REQUEST, 'contestId', null);
	if ($tournament->contract and !$tournament->appId) {
		throw new Q_Exception_RequiredField(array('field' => 'appId'));
	}

	$extra = array();
	foreach (array('prizes', 'windows') as $field) {
		if (!empty($_REQUEST[$field])) {
			$value = is_array($_REQUEST[$field])
				? $_REQUEST[$field]
				: Q::json_decode($_REQUEST[$field], true);
			$extra[$field] = $value;
		}
	}
	foreach (array('doubleRoundRobin', 'consolation', 'byeScore') as $field) {
		if (isset($_REQUEST[$field])) {
			$extra[$field] = $_REQUEST[$field];
		}
	}
	if ($extra) {
		$tournament->setExtra($extra);
	}
	$tournament->save();

	Q_Response::setSlot('tournament', array(
		'stream' => $stream->exportArray(),
		'format' => $format,
		'gameId' => $gameId,
		'state' => 'open'
	));
}

/**
 * Enter a tournament.
 *
 * Anyone who can participate in the tournament stream can enter. The entrant is
 * the user for user tournaments, or a team stream they own for team tournaments.
 */
function _Games_tournament_enter($userId)
{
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
	if ($tournament->state !== 'open') {
		throw new Games_Exception_WrongPhase(array('phase' => $tournament->state));
	}
	if ($tournament->entrantsMax) {
		// Withdrawn entries keep their row, so they must not use up a place.
		$count = count($tournament->entrants('entered')) + count($tournament->entrants('active'));
		if ($count >= (int)$tournament->entrantsMax) {
			throw new Games_Exception_Full();
		}
	}

	$entrantId = $userId;
	$members = array($userId);
	if ($tournament->entrantType === 'team') {
		Q_Request::requireFields(array('teamStreamName'), true);
		$teamStreamName = $_REQUEST['teamStreamName'];
		$teamStream = Streams::fetchOne($userId, $publisherId, $teamStreamName, true);
		if (!$teamStream->testAdminLevel('own')) {
			throw new Users_Exception_NotAuthorized();
		}
		$entrantId = $teamStreamName;
		$members = Streams_Participant::getUserIds(
			$publisherId, $teamStreamName, 'participating'
		);
	}

	$entrant = new Games_Entrant();
	$entrant->publisherId = $publisherId;
	$entrant->streamName = $streamName;
	$entrant->entrantId = $entrantId;
	if ($entrant->retrieve()) {
		if ($entrant->status === 'entered' or $entrant->status === 'active') {
			throw new Games_Exception_AlreadySubmitted();
		}
		if ($entrant->status === 'withdrawn') {
			$entrant->status = 'entered';
			$entrant->save();
			Q_Response::setSlot('result', array(
				'entrantId' => $entrantId, 'status' => 'entered', 'rejoined' => true
			));
			return;
		}
	}

	$entrant->entrantType = $tournament->entrantType;
	$entrant->status = 'entered';
	$entrant->members = Q::json_encode($members);
	$entrant->save(true);

	$stream->join(array('userId' => $userId, 'subscribed' => true));

	$stream->post($userId, array(
		'type' => 'Games/tournament/entered',
		'content' => '',
		'instructions' => Q::json_encode(array(
			'entrantId' => $entrantId,
			'entrantType' => $tournament->entrantType,
			'count' => count($tournament->entrants())
		))
	), true);

	Q_Response::setSlot('result', array(
		'entrantId' => $entrantId,
		'status' => 'entered',
		'count' => count($tournament->entrants())
	));
}
