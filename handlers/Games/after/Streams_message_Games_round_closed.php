<?php

/**
 * When an activity round closes, report it to whatever tournament pairing it
 * belongs to.
 *
 * The mirror of the Games/game/ended hook. A round opened by a bracket carries
 * the same `tournament` attribute a match game does, so both arrive at
 * Games_Tournament::reportResult() and the bracket never learns which engine
 * settled the pairing.
 *
 * A round opened by an organizer directly has no such attribute and this returns
 * without touching anything.
 *
 * @module Games
 */
function Games_after_Streams_message_Games_round_closed($params)
{
	$stream = $params['stream'];
	$message = $params['message'];
	$instructions = $message->getAllInstructions();

	$ref = $stream->getAttribute('tournament', null);
	if (!$ref) {
		return; // a standalone round, not part of a bracket
	}

	// Translate the round's ranking into the shape reportResult() expects. The
	// top-ranked entrant is the winner; a tie at the top is a draw, because a
	// bracket that silently picks one of two equal captions is worse than one
	// that says they tied.
	$top = Q::ifset($instructions, 'top', array());
	$winners = array();
	$outcome = 'win';
	if (count($top) >= 1) {
		$best = (float)Q::ifset($top, 0, 'score', 0);
		foreach ($top as $entry) {
			if ((float)Q::ifset($entry, 'score', 0) < $best) {
				break;
			}
			$id = Q::ifset($entry, 'submissionId', null);
			if ($id) {
				$winners[] = $id;
			}
		}
		if (count($winners) > 1) {
			$outcome = 'draw';
			$winners = array();
		}
	}
	if (!$top) {
		$outcome = 'abandoned';
	}

	try {
		Games_Tournament::reportResult($stream, compact('outcome', 'winners'));
	} catch (Exception $e) {
		// Bookkeeping must not roll back a round people already played. The
		// result is recoverable by hand from the message log.
		Q::log("Games: reportResult failed for {$stream->publisherId} "
			. "{$stream->name}: " . $e->getMessage());
	}
}
