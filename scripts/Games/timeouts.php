<?php
/**
 * Expire clocks on games nobody is watching.
 *
 * The lazy path in Games_Clock covers any game somebody loads, which is most of
 * them. This exists for the rest: a correspondence game where both players have
 * closed the tab, or a table abandoned mid-hand. Run it on cron every minute.
 *
 *   php scripts/Games/timeouts.php
 *
 * Games_Clock::expire() re-reads inside a transaction and returns false if the
 * phase already changed, so running this alongside live traffic is safe.
 *
 * @module Games
 */

if (!defined('RUNNING_FROM_APP')) {
	die("This script must be run from an app context.\n");
}

$grace = (int)Q_Config::get('Games', 'timeout', 'graceSeconds', 3);
$cutoff = time() - $grace;

// Candidates only — the attribute is JSON, so the deadline can't be indexed.
// Narrow by type and updatedTime first, then filter in PHP.
$types = array();
foreach (Q_Config::get('Games', 'games', array()) as $gameId => $config) {
	$types[] = "Games/game/$gameId";
}
if (!$types) {
	echo "No games registered.\n";
	exit(0);
}

$offset = 0;
$limit = 200;
$expired = 0;
$scanned = 0;

do {
	$streams = Streams_Stream::select('*')
		->where(array(
			'type' => $types,
			'closedTime' => null
		))
		->orderBy('updatedTime', false)
		->limit($limit, $offset)
		->fetchDbRows();

	foreach ($streams as $stream) {
		++$scanned;
		if ($stream->getAttribute('phase') !== 'playing') {
			continue;
		}
		$deadline = (int)$stream->getAttribute('deadline', 0);
		if (!$deadline or $deadline > $cutoff) {
			continue;
		}
		try {
			if (Games_Clock::expire($stream)) {
				++$expired;
				echo "expired {$stream->publisherId} {$stream->name}\n";
			}
		} catch (Exception $e) {
			echo "error on {$stream->publisherId} {$stream->name}: "
				. $e->getMessage() . "\n";
		}
	}
	$offset += $limit;
} while (count($streams) === $limit);

echo "scanned $scanned, expired $expired\n";
