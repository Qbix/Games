<?php

/**
 * Make a move. The only way state changes in any game.
 *
 * POST Games/move
 *   publisherId, streamName  the game
 *   move                     JSON, engine-specific
 *   moveCount                the client's view of how many moves have been made
 *
 * @module Games
 */
function Games_move_post()
{
	$user = Users::loggedInUser(true);
	$userId = $user->id;

	Q_Request::requireFields(array('publisherId', 'streamName', 'move', 'moveCount'), true);
	$publisherId = $_REQUEST['publisherId'];
	$streamName = $_REQUEST['streamName'];
	$move = is_array($_REQUEST['move'])
		? $_REQUEST['move']
		: Q::json_decode($_REQUEST['move'], true);
	$clientMoveCount = (int)$_REQUEST['moveCount'];

	$criteria = compact('publisherId') + array('name' => $streamName);
	$begin = Streams_Stream::begin();
	$begin->execute(null, $begin->shard(null, $criteria));

	try {
		$stream = Streams::fetchOne($userId, $publisherId, $streamName, true);
		$gameId = Games::gameId($stream->type);
		$engine = Games::engine($gameId);

		$participant = $stream->participant($userId);
		if (!$participant or $participant->state !== 'participating') {
			throw new Users_Exception_NotAuthorized();
		}
		if ($stream->getAttribute('phase') !== 'playing') {
			throw new Games_Exception_WrongPhase(array(
				'phase' => $stream->getAttribute('phase')
			));
		}

		// Turn check. For team games the turn holds a teamId.
		$turn = $stream->getAttribute('turn');
		// NB: || not "or" — "or" binds looser than "=" and would make this
		// assignment always truthy, silently disabling the turn check.
		$mine = ($turn === $userId)
			|| ($turn && $turn === Games::team($participant));
		if (!$mine) {
			throw new Games_Exception_NotYourTurn(array('turn' => $turn));
		}

		// Optimistic concurrency. Two clients racing on the same turn both pass
		// the check above; only the one whose moveCount matches gets through.
		// The loser retries against the position it now sees rather than
		// silently overwriting. Cheaper than SELECT FOR UPDATE on the hot path
		// and it also catches a stale client replaying an old move.
		$moveCount = (int)$stream->getAttribute('moveCount', 0);
		if ($clientMoveCount !== $moveCount) {
			throw new Games_Exception_StaleMove(array(
				'expected' => $moveCount,
				'received' => $clientMoveCount
			));
		}

		$state = $stream->getAttribute('state', array());
		$private = Games::playerState($publisherId, $streamName, $userId);
		$secret = Games::secret($publisherId, $streamName);

		$r = $engine->apply($state, $userId, $move, $private['content'], $secret);

		// Persist private state first. If the request dies after this, the
		// player has cards that were never announced, which is recoverable.
		// The reverse — an announced move whose cards never landed — is not.
		if (!empty($r['private'])) {
			foreach ($r['private'] as $uid => $content) {
				Games::setPlayerState($publisherId, $streamName, $uid, $content, $gameId);
			}
		}
		if (isset($r['secret'])) {
			Games::setSecret($publisherId, $streamName, $r['secret'], $gameId);
		}

		$attributes = array(
			'state' => $r['state'],
			'turn' => Q::ifset($r, 'turn', ''),
			'moveCount' => $moveCount + 1
		);
		if (!empty($r['over'])) {
			$attributes['phase'] = 'over';
			$attributes['turn'] = '';
		} else {
			$clock = Q_Config::get('Games', 'games', $gameId, 'clock', null);
			if ($clock) {
				$attributes['deadline'] = Games_Clock::advance(
					$stream, $userId, $clock, $attributes['turn']
				);
			}
		}
		$stream->setAttribute($attributes);

		// Deliberately save() rather than changed(). changed() posts a
		// Streams/changed alongside our own message, and we want exactly one
		// message per move so the ordinal sequence is the move sequence and a
		// replay is a straight read of the message log. The client applies the
		// diff from Games/game/moved, per the Streams convention; attributes
		// remain authoritative on a full refresh.
		$stream->save();

		$stream->post($userId, array(
			'type' => 'Games/game/moved',
			'content' => Q::ifset($r, 'content', ''),
			'instructions' => Q::json_encode(Q::ifset($r, 'public', array()))
		), true);

		if (!empty($r['over'])) {
			Games_Result::record($stream, $gameId, $r);
			$secretRow = new Games_Secret();
			$secretRow->publisherId = $publisherId;
			$secretRow->streamName = $streamName;
			$reveal = $secretRow->retrieve() ? $secretRow->seed : null;
			$stream->post($userId, array(
				'type' => 'Games/game/ended',
				'content' => Q::ifset($r, 'outcome', ''),
				'instructions' => Q::json_encode(array(
					'outcome' => Q::ifset($r, 'outcome', ''),
					'winners' => Q::ifset($r, 'winners', array()),
					'seed' => $reveal // players can now verify the shuffle
				))
			), true);
		}

		$commit = Streams_Stream::commit();
		$commit->execute(null, $commit->shard(null, $criteria));
	} catch (Exception $e) {
		$rollback = Streams_Stream::rollback();
		$rollback->execute(null, $rollback->shard(null, $criteria));
		throw $e;
	}

	// Pay the pot out only after the transaction has committed.
	// Assets_Credits::transfer() opens its own transaction, and a nested BEGIN
	// implicitly commits the outer one in MySQL. Games_Wager::settle() is
	// idempotent, so the clock path calling it too is harmless.
	$paidOut = 0;
	if (!empty($r['over'])) {
		try {
			$paidOut = Games_Wager::settle(
				$stream, Q::ifset($r, 'winners', array()), Q::ifset($r, 'outcome', 'win')
			);
		} catch (Exception $e) {
			// The game is legitimately over and recorded. A stuck payout is
			// visible in the stream attributes and retryable; throwing here
			// would tell the player their winning move failed.
			Q::log("Games/move: payout failed on $streamName: " . $e->getMessage());
		}
	}

	Q_Response::setSlot('result', array(
		'moveCount' => $moveCount + 1,
		'turn' => Q::ifset($r, 'turn', ''),
		'over' => !empty($r['over']),
		'paidOut' => $paidOut
	));
}
