<?php

/**
 * Run an activity round: open it, advance its phase, close it.
 *
 * hostStreamName is any stream the caller can manage — a Calendars/event, a
 * community, a chat, a Games/event if the app has nothing else. The type is
 * never checked. Its participants are the players, its adminLevel decides who
 * can drive the round, and the game relates to it with type Games/rounds.
 *
 * POST Games/play
 *   publisherId, hostStreamName
 *   action = open | submitting | voting | close | reshuffle
 *   [gameId]           for open
 *   [roundStreamName]  for everything else
 *   [size]             for reshuffle
 *
 * Phases: waiting → grouping → submitting → voting → over.
 * The organizer drives them. Timed auto-advance is a config option on top of
 * this, not a replacement for it — in a loud room somebody with a microphone is
 * the actual clock, and a round that closes while six people are still arguing
 * about a caption is worse than one that runs long.
 *
 * @module Games
 */
function Games_play_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'hostStreamName', 'action'), true);
	$publisherId = $_REQUEST['publisherId'];
	$hostStreamName = $_REQUEST['hostStreamName'];
	$action = $_REQUEST['action'];

	$hostStream = Streams::fetchOne($userId, $publisherId, $hostStreamName, true);
	if (!$hostStream->testAdminLevel('manage')) {
		throw new Users_Exception_NotAuthorized();
	}

	if ($action === 'open') {
		Q_Request::requireFields(array('gameId'), true);
		$gameId = $_REQUEST['gameId'];
		$activity = Games_Activity::forGame($gameId);

		$roundStream = Streams::create($userId, $publisherId, "Games/round/$gameId", Games::levels('Games/round') + array(
			'title' => Q::ifset($_REQUEST, 'title', $gameId),
			'attributes' => Q::json_encode(array(
				'gameId' => $gameId,
				'hostStreamName' => $hostStreamName,
				'phase' => 'waiting',
				'promptIndex' => _Games_play_nextPromptIndex($publisherId, $hostStreamName),
				'openedTime' => time()
			))
		), array(
			'relate' => array(
				'publisherId' => $publisherId,
				'streamName' => $hostStreamName,
				'type' => 'Games/rounds',
				'weight' => time()
			),
			'skipAccess' => true
		));

		// Computed once, stored on the round. A prompt that differs between two
		// people looking at the same projector is a bug that is easy to write by
		// generating it per request.
		$roundStream->setAttribute('prompt', $activity->prompt($roundStream, $hostStream));
		$roundStream->changed($userId);

		Q_Response::setSlot('round', array(
			'publisherId' => $publisherId,
			'streamName' => $roundStream->name,
			'gameId' => $gameId,
			'phase' => 'waiting',
			'phases' => $activity->phases(),
			'prompt' => $roundStream->getAttribute('prompt')
		));
		return;
	}

	Q_Request::requireFields(array('roundStreamName'), true);
	$roundStream = Streams::fetchOne(
		$userId, $publisherId, $_REQUEST['roundStreamName'], true
	);
	$gameId = $roundStream->getAttribute('gameId');
	$activity = Games_Activity::forGame($gameId);

	switch ($action) {
		case 'reshuffle':
			$size = (int)Q::ifset($_REQUEST, 'size', 4);
			$groups = Games_Group::reshuffle($roundStream, $hostStream, $size);
			$created = array();
			foreach ($groups as $members) {
				if (!$members) {
					continue;
				}
				$group = Streams::create($userId, $publisherId, 'Games/group', array(
					'title' => 'Group',
					'attributes' => Q::json_encode(array(
						'roundStreamName' => $roundStream->name,
						'formedTime' => time()
					))
				), array(
					'relate' => array(
						'publisherId' => $publisherId,
						'streamName' => $roundStream->name,
						'type' => 'Games/groups',
						'weight' => time()
					),
					'skipAccess' => true
				));
				foreach ($members as $memberId) {
					$group->join(array('userId' => $memberId, 'subscribed' => true));
				}
				$created[] = array('streamName' => $group->name, 'size' => count($members));
			}
			$roundStream->setAttribute('phase', 'grouping');
			$roundStream->changed($userId);
			Q_Response::setSlot('result', array('groups' => $created));
			return;

		case 'close':
			$submissions = Games_Submission::forRound($publisherId, $roundStream->name);
			foreach ($submissions as $submission) {
				$submission->rescore($activity, $roundStream);
			}
			// Re-read: rescore may have reordered them.
			$submissions = Games_Submission::forRound($publisherId, $roundStream->name);
			$activity->finish($roundStream, $submissions);

			_Games_play_writeStandings($hostStream, $roundStream, $submissions);

			$roundStream->setAttribute('phase', 'over');
			$roundStream->setAttribute('closedTime', time());
			$roundStream->changed($userId);

			$ranked = array();
			foreach ($submissions as $i => $submission) {
				$ranked[] = $submission->exportArray(array(
					'asUserId' => $userId, 'revealed' => true, 'answers' => true
				)) + array('rank' => $i + 1);
			}
			$roundStream->post($userId, array(
				'type' => 'Games/round/closed',
				'content' => '',
				'instructions' => Q::json_encode(array(
					'top' => array_slice($ranked, 0, 10)
				))
			), true);
			Q_Response::setSlot('result', array('phase' => 'over', 'ranked' => $ranked));
			return;

		default:
			// Any phase the game declares. Advancing to one that isn't in its
			// list is a client bug, not a new phase.
			$phases = $activity->phases();
			if (!in_array($action, $phases, true) or $action === 'waiting') {
				throw new Q_Exception_BadValue(array(
					'internal' => 'action',
					'problem' => "$action is not one of open, reshuffle, close, "
						. implode(', ', array_slice($phases, 1))
				));
			}
			$roundStream->setAttribute('phase', $action);
			$roundStream->setAttribute($action . 'Time', time());
			$roundStream->changed($userId);
			$roundStream->post($userId, array(
				'type' => 'Games/round/phase',
				'content' => $action,
				'instructions' => Q::json_encode(array(
					'phase' => $action,
					'phases' => $phases
				))
			), true);
			Q_Response::setSlot('result', array('phase' => $action));
			return;

	}
}

/**
 * So a second caption round at the same event asks a different question.
 */
function _Games_play_nextPromptIndex($publisherId, $hostStreamName)
{
	$rows = Streams_RelatedTo::select('COUNT(1)')->where(array(
		'toPublisherId' => $publisherId,
		'toStreamName' => $hostStreamName,
		'type' => 'Games/rounds'
	))->execute()->fetchAll(PDO::FETCH_COLUMN, 0);
	return (int)Q::ifset($rows, 0, 0);
}

/**
 * Points to everyone who placed, and a standing row per entrant per event.
 *
 * Both assets_leader (via Assets_Earned) and games_standing get written. They
 * answer different questions: assets_leader is "today, across the community",
 * games_standing is "this entrant, across this series", which is what makes
 * "fourth today, third last time" a single query.
 */
function _Games_play_writeStandings($hostStream, $roundStream, array $submissions)
{
	$publisherId = $hostStream->publisherId;
	$seriesId = (string)$hostStream->getAttribute('seriesId', '');
	// Ranked within size class, not against each other. A pair and a group of
	// six are not competing at the same thing, and the bigger prize for the
	// bigger group is what makes going to meet a fourth person the winning move.
	$byClass = Games_Prizes::rank($submissions);

	foreach ($byClass as $prizeClass => $entries) {
	foreach ($entries as $i => $submission) {
		$award = Games_Prizes::award($prizeClass, $i + 1);
		if ($award <= 0) {
			continue;
		}
		$userIds = $submission->entrantType === 'user'
			? array($submission->submissionId)
			: Games_Group::members(
				$publisherId, Games_Group::streamName($submission->submissionId)
			);
		if (!$userIds) {
			$userIds = array($submission->byUserId);
		}
		foreach ($userIds as $userId) {
			$standing = new Games_Standing();
			$standing->publisherId = $publisherId;
			$standing->seriesId = $seriesId;
			$standing->entrantId = $userId;
			$standing->hostStreamName = $hostStream->name;
			// A row that does not exist yet has no fields to read, points included.
			$exists = $standing->retrieve();
			$standing->entrantType = 'user';
			$standing->points = ($exists ? (float)$standing->points : 0.0) + $award;
			$standing->rank = $i + 1;
			$standing->endedTime = time();
			$standing->save(true);

			Assets_Earned::badge($userId, 'Games/placed', array(
				'publisherId' => $publisherId,
				'streamName' => $roundStream->name,
				'earnedTime' => time(),
				'duplicate' => true
			));
		}
	}
	}
}
