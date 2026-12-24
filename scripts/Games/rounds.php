<?php
/**
 * Advance judged rounds whose windows have elapsed.
 *
 *   * * * * * php scripts/Games/rounds.php
 *
 * Judged rounds move through a timed lifecycle (entering → playing → judging →
 * revoking → settled) and something has to notice when a window closes. This is
 * that something.
 *
 * Non-judged rounds do not need this: they are event-driven from game results
 * through reportResult() → closeRound(). Running this on those does nothing
 * wrong — it simply finds no due rows.
 *
 * @module Games
 */

if (!defined('RUNNING_FROM_APP')) {
	die("This script must be run from an app context.\n");
}

$now = time();
$advanced = 0;
$settled = 0;

// Rounds whose judging window just opened.
$entering = Games_TournamentRound::select('*')->where(array(
	'state' => 'entering',
	'judgingTime <=' => date('Y-m-d H:i:s', $now)
))->fetchDbRows();

foreach ($entering as $round) {
	$round->state = 'playing';
	$round->save();
	++$advanced;
	echo "playing  {$round->publisherId} {$round->streamName} round {$round->ordinal}\n";
}

// Rounds that should move from playing to judging.
$playing = Games_TournamentRound::select('*')->where(array(
	'state' => 'playing',
	'judgingTime <=' => date('Y-m-d H:i:s', $now)
))->fetchDbRows();

foreach ($playing as $round) {
	$round->state = 'judging';
	$round->save();
	++$advanced;
	echo "judging  {$round->publisherId} {$round->streamName} round {$round->ordinal}\n";

	$stream = Streams::fetchOne(
		null, $round->publisherId, $round->streamName, true
	);
	$stream->post($round->publisherId, array(
		'type' => 'Games/tournament/round',
		'content' => $round->title . ': judging open',
		'instructions' => Q::json_encode(array(
			'ordinal' => (int)$round->ordinal,
			'state' => 'judging'
		))
	), true);
}

// Rounds that should move from judging to revoking.
$judging = Games_TournamentRound::select('*')->where(array(
	'state' => 'judging',
	'revokeTime <=' => date('Y-m-d H:i:s', $now)
))->fetchDbRows();

foreach ($judging as $round) {
	$round->state = 'revoking';
	$round->save();
	++$advanced;
	echo "revoking {$round->publisherId} {$round->streamName} round {$round->ordinal}\n";
}

// Rounds whose revoke window has closed — settle them.
$revoking = Games_TournamentRound::select('*')->where(array(
	'state' => 'revoking',
	'endTime <=' => date('Y-m-d H:i:s', $now)
))->fetchDbRows();

foreach ($revoking as $round) {
	$tournament = new Games_Tournament();
	$tournament->publisherId = $round->publisherId;
	$tournament->streamName = $round->streamName;
	if (!$tournament->retrieve()) {
		echo "skip     {$round->streamName}: no tournament row\n";
		continue;
	}
	try {
		$tournament->closeRound($round->publisherId, $round->ordinal);
		++$settled;
		echo "settled  {$round->publisherId} {$round->streamName} round {$round->ordinal}\n";
	} catch (Exception $e) {
		echo "error    {$round->streamName} round {$round->ordinal}: "
			. $e->getMessage() . "\n";
	}
}

echo "advanced $advanced, settled $settled\n";
