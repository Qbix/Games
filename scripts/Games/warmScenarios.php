<?php
/**
 * Pre-generate scenes for an event's interest combinations.
 *
 *   php scripts/Games/warmScenarios.php --publisherId=... --hostStreamName=... [--limit=200]
 *
 * Worth running before an event and not during one. A cache hit at scan time is
 * the difference between a suggestion appearing while two people are still
 * looking at each other's phones and not appearing at all — Games/scan looks up
 * only, deliberately, because an LLM call at that moment makes meeting somebody
 * feel slow.
 *
 * Singles first, then pairs, because singles are what suggest() falls back to
 * and there are few enough of them to always finish. Pairs are where the
 * combinatorics start, which is why there is a limit at all.
 *
 * @module Games
 */

if (!defined('RUNNING_FROM_APP')) {
	die("This script must be run from an app context.\n");
}

$o = getopt('', array('publisherId::', 'hostStreamName::', 'limit::', 'sizes::'));
if (empty($o['publisherId']) or empty($o['hostStreamName'])) {
	die("usage: --publisherId=... --hostStreamName=...\n");
}
$limit = isset($o['limit']) ? (int)$o['limit'] : 200;
$sizes = isset($o['sizes'])
	? array_map('intval', explode(',', $o['sizes']))
	: array(2, 3, 4);

$hostStream = Streams::fetchOne(
	null, $o['publisherId'], $o['hostStreamName'], true
);
$interests = array_values(Games_Event::interests($hostStream));
if (!$interests) {
	die("that host has no interest set — nothing to warm\n");
}

printf("%d interests, sizes %s, limit %d\n",
	count($interests), implode('/', $sizes), $limit);

$started = microtime(true);
$written = Games_Scenarios::warm($interests, $sizes, $limit);
printf("wrote %d scenes in %.1fs\n", $written, microtime(true) - $started);

if ($written >= $limit) {
	echo "hit the limit — raise --limit to keep going\n";
}
