<?php

/**
 * What a client is shown of one activity round.
 *
 * The round page, the Games/round slot and the Games/host card all read a
 * round the same way, so the rules for what a viewer may see sit here once:
 * entries stay hidden until voting starts, the answer key stays hidden until
 * the round is over, and your own entry is always yours to see.
 *
 * @class Games_Round
 */
class Games_Round
{
	/**
	 * The state of a round for one viewer.
	 *
	 * @method state
	 * @static
	 * @param {Streams_Stream} $round the round stream, fetched as the viewer
	 * @param {string} $userId the viewer, or '' for the anonymous public
	 * @param {Streams_Stream} [$host] the host stream, fetched as the viewer, when the caller has it
	 * @param {array} [$options]
	 * @param {boolean} [$options.counts=false] show the running vote counts to this viewer, which is what the projector does
	 * @return {array}
	 */
	static function state($round, $userId, $host = null, $options = array())
	{
		$publisherId = $round->publisherId;
		$gameId = $round->getAttribute('gameId');
		$activity = Games_Activity::forGame($gameId);
		$config = Q_Config::get('Games', 'games', $gameId, array());
		$phase = $round->getAttribute('phase', 'waiting');
		$phases = $activity->phases();
		$hostStreamName = $round->getAttribute('hostStreamName');
		if (!$host and $hostStreamName) {
			$host = Streams::fetchOne($userId, $publisherId, $hostStreamName);
		}
		$canManage = ($userId and $host and $host->testAdminLevel('manage'));
		$entrant = Q::ifset($config, 'entrant', 'user');

		$submissions = Games_Submission::forRound($publisherId, $round->name, 100);
		$over = ($phase === 'over');
		$revealed = $over || $phase === 'voting' || $activity->revealsEarly();

		// the group this viewer is in, and so the submission that is theirs
		$group = null;
		$myId = $userId;
		if ($userId and $entrant === 'group') {
			$groupStream = Games_Group::forUser($round, $userId);
			if ($groupStream) {
				$myId = Games_Group::idOf($groupStream->name);
				$group = array(
					'id' => $myId,
					'streamName' => $groupStream->name,
					'members' => self::names(Games_Group::members($publisherId, $groupStream->name))
				);
			} else {
				$myId = '';
			}
		}

		// what this viewer has already voted
		$voted = array();
		if ($userId and $submissions) {
			$forIds = array();
			foreach ($submissions as $s) {
				$forIds[Games_Submission::voteId($publisherId, $round->name, $s->submissionId)] = $s->submissionId;
			}
			$rows = Users_Vote::select('forId, value')->where(array(
				'userId' => $userId,
				'forType' => 'Games/submission',
				'forId' => array_keys($forIds)
			))->fetchAll(PDO::FETCH_ASSOC);
			foreach ($rows as $row) {
				$voted[$forIds[$row['forId']]] = (float)$row['value'];
			}
		}

		// Arrival order is the stable one. Sorting by score while people are
		// still voting moves entries under their fingers and rewards the leader.
		$arrival = array();
		foreach ($submissions as $s) {
			$arrival[] = $s;
		}
		usort($arrival, function ($a, $b) {
			$c = strcmp((string)$a->insertedTime, (string)$b->insertedTime);
			return $c ? $c : strcmp((string)$a->submissionId, (string)$b->submissionId);
		});
		$position = array();
		foreach ($arrival as $i => $s) {
			$position[$s->submissionId] = $i + 1;
		}
		$listed = $over ? $submissions : $arrival;

		$mine = null;
		$entries = array();
		foreach ($listed as $i => $s) {
			$isMine = ($myId !== '' and $s->submissionId === $myId)
				|| ($userId and $s->byUserId === $userId);
			$row = $s->exportArray(array(
				'asUserId' => $userId,
				'revealed' => $revealed,
				'answers' => $over
			));
			if ($isMine) {
				$mine = $row;
			}
			if (!$revealed) {
				continue; // counted, never listed, until voting opens
			}
			$row['rank'] = $i + 1;
			$row['mine'] = $isMine;
			$row['displayName'] = $s->entrantType === 'user'
				? Streams::displayName($s->submissionId, array('short' => true, 'html' => false))
				: self::groupLabel($position[$s->submissionId], $s->entrantCount);
			$row['canVote'] = (bool)($userId and $phase === 'voting'
				and $activity->canVote($s, $userId, $round));
			$row['voted'] = array_key_exists($s->submissionId, $voted) ? $voted[$s->submissionId] : null;
			if (!$over and !$canManage and empty($options['counts'])) {
				$row['voteCount'] = null; // a running tally tells people who to join
			}
			$entries[] = $row;
		}

		$state = array(
			'publisherId' => $publisherId,
			'streamName' => $round->name,
			'roundId' => self::idOf($round->name),
			'gameId' => $gameId,
			'title' => Q::ifset($config, 'title', $gameId),
			'tool' => Q::ifset($config, 'tool', ''),
			'entrant' => $entrant,
			'phase' => $phase,
			'phases' => $phases,
			'prompt' => $round->getAttribute('prompt'),
			'hostStreamName' => $hostStreamName,
			'canManage' => (bool)$canManage,
			'loggedIn' => (bool)$userId,
			'submitted' => count($submissions),
			'present' => self::present($publisherId, $hostStreamName),
			'allowsResubmit' => $activity->allowsResubmit(),
			'mine' => $mine,
			'client' => $activity->clientState($round, $host, $userId),
			'group' => $group,
			'entries' => $entries,
			'groupSize' => (int)Q::ifset($config, 'groupSize', 3),
			'openedTime' => (int)$round->getAttribute('openedTime', 0),
			'urls' => array(
				'screen' => Games::url('screen', array('publisherId' => $publisherId, 'roundId' => self::idOf($round->name))),
				'round' => Games::url('round', array('gameId' => $gameId, 'publisherId' => $publisherId, 'roundId' => self::idOf($round->name)))
			)
		);
		if ($canManage) {
			$state['next'] = self::next($phase, $phases, $entrant);
		}
		return $state;
	}

	/**
	 * The one thing a director does next, so the page can offer a single button.
	 *
	 * @method next
	 * @static
	 * @return {array|null} {action, label, size?} or null when the round is over
	 */
	static function next($phase, array $phases, $entrant)
	{
		if ($phase === 'over') {
			return null;
		}
		$i = array_search($phase, $phases, true);
		$following = ($i === false) ? null : Q::ifset($phases, $i + 1, null);
		if ($following === 'grouping' and $entrant !== 'group') {
			$following = Q::ifset($phases, $i + 2, null);
		}
		if ($following === 'over') {
			return array('action' => 'close');
		}
		if ($following === 'grouping') {
			return array('action' => 'reshuffle');
		}
		if ($phase === 'grouping') {
			return array('action' => $following);
		}
		return $following ? array('action' => $following) : null;
	}

	/**
	 * What the Games card on a host (an event, usually) shows.
	 *
	 * Everyone who can read the host sees its rounds. Only someone who can
	 * manage it is offered the games to open, because opening a round is what
	 * Games/play checks.
	 *
	 * @method hostState
	 * @static
	 * @param {Streams_Stream} $host fetched as the viewer
	 * @param {string} $userId
	 * @return {array}
	 */
	static function hostState($host, $userId)
	{
		$publisherId = $host->publisherId;
		$canManage = (bool)($userId and $host->testAdminLevel('manage'));
		$games = array();
		if ($canManage) {
			foreach (Q_Config::get('Games', 'games', array()) as $gameId => $config) {
				if (!is_array($config) or Q::ifset($config, 'kind', 'match') !== 'activity') {
					continue;
				}
				$games[] = array(
					'gameId' => $gameId,
					'title' => Q::ifset($config, 'title', $gameId),
					'entrant' => Q::ifset($config, 'entrant', 'user')
				);
			}
		}
		$rounds = array();
		$current = null;
		$newest = null;
		foreach (self::forHost($host, $userId, 10) as $round) {
			$gameId = $round->getAttribute('gameId');
			$phase = $round->getAttribute('phase', 'waiting');
			$prompt = $round->getAttribute('prompt');
			$summary = array(
				'streamName' => $round->name,
				'roundId' => self::idOf($round->name),
				'gameId' => $gameId,
				'title' => Q::ifset(Q_Config::get('Games', 'games', $gameId, array()), 'title', $gameId),
				'phase' => $phase,
				'prompt' => is_array($prompt) ? Q::ifset($prompt, 'text', '') : '',
				'url' => Games::url('round', array('gameId' => $gameId, 'publisherId' => $publisherId, 'roundId' => self::idOf($round->name)))
			);
			if ($current === null and $phase !== 'over') {
				$current = $summary['streamName'];
			}
			if ($newest === null) {
				$newest = $round;
			}
			$rounds[] = $summary;
		}
		if ($current === null and $newest) {
			// A round that has just closed stays on the card, so everybody sees the results
			// before the card goes back to offering the games.
			$minutes = (int)Q_Config::get('Games', 'host', 'resultsMinutes', 30);
			$closed = (int)$newest->getAttribute('closedTime', 0);
			if ($closed and time() - $closed < $minutes * 60) {
				$current = $newest->name;
			}
		}
		$hostId = self::idOf($host->name);
		return array(
			'publisherId' => $publisherId,
			'hostStreamName' => $host->name,
			'hostId' => $hostId,
			'canManage' => $canManage,
			'loggedIn' => (bool)$userId,
			'games' => $games,
			'rounds' => $rounds,
			'current' => $current,
			'urls' => array(
				'event' => Games::url('event', array('publisherId' => $publisherId, 'hostId' => $hostId)),
				'standings' => Games::url('standings', array('publisherId' => $publisherId, 'hostId' => $hostId)),
				'gallery' => Games::url('gallery', array('publisherId' => $publisherId, 'hostId' => $hostId)),
				'tournaments' => Games::url('tournaments')
			)
		);
	}

	/**
	 * The host stream a page names by the short id at the end of its name.
	 *
	 * A Calendars event Calendars/event/Abc123 is host id Abc123. A host that is
	 * not an event is passed whole as hostStreamName.
	 *
	 * @method resolveHost
	 * @static
	 * @param {string} $publisherId
	 * @param {string} $hostId
	 * @param {string} $userId
	 * @param {string} [$hostStreamName] the whole name, which wins when given
	 * @return {Streams_Stream|null}
	 */
	static function resolveHost($publisherId, $hostId, $userId, $hostStreamName = '')
	{
		$candidates = $hostStreamName
			? array($hostStreamName)
			: array("Calendars/event/$hostId", "Games/event/$hostId");
		foreach ($candidates as $name) {
			$host = Streams::fetchOne($userId, $publisherId, $name);
			if ($host) {
				return $host;
			}
		}
		return null;
	}

	/**
	 * The tournament stream a page names by the short id at the end of its name.
	 * A tournament is Games/tournament/{id} or Games/tournament/{gameId}/{id}.
	 *
	 * @method resolveTournament
	 * @static
	 * @return {Streams_Stream|null}
	 */
	static function resolveTournament($publisherId, $tournamentId, $userId)
	{
		$candidates = array("Games/tournament/$tournamentId");
		foreach (array_keys(Q_Config::get('Games', 'games', array())) as $gameId) {
			$candidates[] = "Games/tournament/$gameId/$tournamentId";
		}
		foreach ($candidates as $name) {
			$stream = Streams::fetchOne($userId, $publisherId, $name);
			if ($stream) {
				return $stream;
			}
		}
		return null;
	}

	/**
	 * The short id in a round's name, which is what the page URLs carry.
	 *
	 * @method idOf
	 * @static
	 * @param {string} $roundStreamName Games/round/{gameId}/{id}
	 * @return {string}
	 */
	static function idOf($roundStreamName)
	{
		return substr($roundStreamName, strrpos($roundStreamName, '/') + 1);
	}

	/**
	 * The rounds of a host, newest first.
	 *
	 * @method forHost
	 * @static
	 * @param {Streams_Stream} $host
	 * @param {string} $userId
	 * @param {integer} [$limit=10]
	 * @return {array} Streams_Stream objects
	 */
	static function forHost($host, $userId, $limit = 10)
	{
		$names = Streams_RelatedTo::select('fromStreamName')->where(array(
			'toPublisherId' => $host->publisherId,
			'toStreamName' => $host->name,
			'type' => 'Games/rounds'
		))->orderBy('weight', false)->limit($limit)->fetchAll(PDO::FETCH_COLUMN, 0);
		if (!$names) {
			return array();
		}
		$streams = Streams::fetch($userId, $host->publisherId, $names);
		$result = array();
		foreach ($names as $name) {
			if (!empty($streams[$name])) {
				$result[] = $streams[$name];
			}
		}
		return $result;
	}

	/**
	 * How many people are on the host, which is who the round's players are.
	 *
	 * @method present
	 * @static
	 * @return {integer}
	 */
	static function present($publisherId, $hostStreamName)
	{
		if (!$hostStreamName) {
			return 0;
		}
		$rows = Streams_Participant::select('COUNT(1)')->where(array(
			'publisherId' => $publisherId,
			'streamName' => $hostStreamName,
			'state' => 'participating'
		))->execute()->fetchAll(PDO::FETCH_COLUMN, 0);
		return (int)Q::ifset($rows, 0, 0);
	}

	/**
	 * Short display names for a list of userIds.
	 *
	 * @method names
	 * @static
	 * @return {array}
	 */
	static function names(array $userIds)
	{
		$names = array();
		foreach ($userIds as $id) {
			$names[] = Streams::displayName($id, array('short' => true, 'html' => false));
		}
		return $names;
	}

	/**
	 * What a group is called on the wall. Nobody is shown a stranger's group id.
	 *
	 * @method groupLabel
	 * @static
	 * @return {string}
	 */
	static function groupLabel($position, $size)
	{
		return "Group $position" . ($size > 1 ? " ($size)" : '');
	}
}
