<?php

/**
 * When a game ends, report it to whatever tournament pairing it belongs to.
 *
 * A tournament game carries a "tournament" attribute pointing back at its
 * pairing. A casual game doesn't, and reportResult returns false without
 * touching anything — so the engine and the move handler need no knowledge of
 * tournaments at all.
 *
 * @module Games
 */
function Games_after_Streams_message_Games_game_ended($params)
{
	$stream = $params['stream'];
	$message = $params['message'];
	$ended = $message->getAllInstructions();

	try {
		Games_Tournament::reportResult($stream, is_array($ended) ? $ended : array());
	} catch (Exception $e) {
		// A tournament bookkeeping failure must not roll back a finished game.
		// The result is recoverable by hand from the message log; an unplayable
		// game is not.
		Q::log("Games: reportResult failed for {$stream->publisherId} "
			. "{$stream->name}: " . $e->getMessage());
	}
}
