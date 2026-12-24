<?php

/**
 * Deal and begin. The only place an engine's setup() runs.
 *
 * POST Games/start
 *   publisherId, streamName
 *
 * Host only. Assigns teams, commits a shuffle seed, calls setup(), writes the
 * private hands, escrows any wager, and posts Games/game/started.
 *
 * @module Games
 */
function Games_start_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'streamName'), true);
	$publisherId = $_REQUEST['publisherId'];
	$streamName = $_REQUEST['streamName'];

	// Everything that must happen before the transaction opens.
	//
	// Assets_Credits::transfer() begins its own transaction when it locks the
	// payer's balance stream, and a nested BEGIN implicitly commits the outer one
	// in MySQL. So stakes are taken first, outside any Streams transaction — and
	// a player who can't cover one finds out while the table is still empty
	// rather than after the cards are on it.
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
	$engine = Games::engine($gameId);
	$config = Q_Config::expect('Games', 'games', $gameId);

	$userIds = Streams_Participant::getUserIds($publisherId, $streamName, 'participating');
	$min = (int)Q::ifset($config, 'players', 'min', 2);
	$max = (int)Q::ifset($config, 'players', 'max', 0);
	if (count($userIds) < $min) {
		throw new Games_Exception_NotEnoughPlayers(array(
			'min' => $min, 'count' => count($userIds)
		));
	}
	if ($max and count($userIds) > $max) {
		throw new Games_Exception_Full();
	}

	$wager = (float)$stream->getAttribute('wager', 0);
	if ($wager > 0) {
		Games_Wager::collect($stream, $userIds, $wager);
		$stream->save(); // persist the pot before dealing
	}

	$criteria = array('publisherId' => $publisherId, 'name' => $streamName);
	$begin = Streams_Stream::begin();
	$begin->execute(null, $begin->shard(null, $criteria));

	try {
		$stream = Streams::fetchOne($userId, $publisherId, $streamName, true);

		// Teams. Balancing is server-side because the whole point is that no
		// player picks the sides.
		$teams = array();
		$teamConfig = Q::ifset($config, 'teams', false);
		if ($teamConfig) {
			$count = (int)Q::ifset($teamConfig, 'count', 2);
			$teams = Games::balance($userIds, $gameId, $count);
			foreach ($teams as $teamId => $members) {
				foreach ($members as $memberId) {
					$p = $stream->participant($memberId);
					if ($p) {
						$p->setExtra('Games/team', $teamId);
						$p->save();
					}
				}
			}
		}

		// Commit to the shuffle before it happens. The hash goes out in the
		// started message; the seed comes back in the ended message, so anyone
		// can replay Games::shuffle() afterwards and confirm the deal.
		list($seed, $commitHash) = Games::newSeed();

		$setup = $engine->setup($userIds, $teams, $seed);

		foreach (Q::ifset($setup, 'private', array()) as $uid => $content) {
			Games::setPlayerState($publisherId, $streamName, $uid, $content, $gameId);
		}
		$secretRow = Games::setSecret(
			$publisherId, $streamName, Q::ifset($setup, 'secret', array()), $gameId
		);
		$secretRow->commitHash = $commitHash;
		$secretRow->seed = $seed; // withheld until Games/game/ended
		$secretRow->save(true);

		$clock = Q::ifset($config, 'clock', null);
		$deadline = $clock ? Games_Clock::start($stream, $userIds, $clock) : 0;

		$stream->setAttribute(array(
			'phase' => 'playing',
			'state' => Q::ifset($setup, 'state', array()),
			'turn' => Q::ifset($setup, 'turn', reset($userIds)),
			'teams' => $teams,
			'moveCount' => 0,
			'startedTime' => time(),
			'deadline' => $deadline
		));
		$stream->save();

		// Counts, never contents. What everyone may know about the deal.
		$dealt = array();
		foreach (Q::ifset($setup, 'private', array()) as $uid => $content) {
			$dealt[$uid] = is_array($content) && isset($content['cards'])
				? count($content['cards'])
				: null;
		}

		$stream->post($userId, array(
			'type' => 'Games/game/started',
			'content' => '',
			'instructions' => Q::json_encode(array(
				'players' => $userIds,
				'teams' => $teams,
				'turn' => $stream->getAttribute('turn'),
				'dealt' => $dealt,
				'commitHash' => $commitHash
			))
		), true);

		$commit = Streams_Stream::commit();
		$commit->execute(null, $commit->shard(null, $criteria));
	} catch (Exception $e) {
		$rollback = Streams_Stream::rollback();
		$rollback->execute(null, $rollback->shard(null, $criteria));
		// The deal failed after stakes were taken. Give them back, outside the
		// transaction we just rolled back.
		if ($wager > 0) {
			try {
				Games_Wager::cancel($stream);
			} catch (Exception $inner) {
				Q::log("Games/start: could not refund stakes on $streamName: "
					. $inner->getMessage());
			}
		}
		throw $e;
	}

	Q_Response::setSlot('result', array(
		'turn' => $stream->getAttribute('turn'),
		'teams' => $stream->getAttribute('teams'),
		'commitHash' => $commitHash
	));
}
