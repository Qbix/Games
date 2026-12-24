<?php
/**
 * Drain the photo render queue.
 *
 * Jobs are Streams/task streams related to their round with type Games/renders,
 * so there is no queue table — the state and progress live in the task's
 * attributes and the phones watching it get every update as a
 * Streams/task/progress message.
 *
 *   php scripts/Games/render.php [--loop] [--limit=N]
 *
 * Run several in parallel during an event. Games_Photo::claimTask() writes
 * 'assigned' and re-reads, so a racing worker finds it taken and moves on.
 *
 * @module Games
 */

if (!defined('RUNNING_FROM_APP')) {
	die("This script must be run from an app context.\n");
}

set_time_limit(0);

$options = getopt('', array('loop', 'limit::', 'sleep::'));
$loop = isset($options['loop']);
$limit = isset($options['limit']) ? (int)$options['limit'] : 0;
$sleep = isset($options['sleep']) ? (int)$options['sleep'] : 2;

$done = 0;
$failed = 0;
$handed = 0;

do {
	$task = Games_Photo::claimTask();
	if (!$task) {
		if (!$loop) {
			break;
		}
		sleep($sleep);
		continue;
	}

	$started = microtime(true);
	try {
		$stream = Games_Photo::render($task);
		if (!$stream) {
			// Handed off. In diffusion and hybrid modes the last pass belongs to
			// scripts/Games/render.js, because it is the pass that can stream
			// partial frames and PHP cannot hold open the SSE connection to
			// OpenAI. Phones are on the normal socket either way.
			++$handed;
			printf("staged %s for node (%s) in %.1fs\n",
				$task->name, $task->getAttribute('stage'), microtime(true) - $started);
		} else {
			++$done;
			printf("rendered %s in %.1fs -> %s\n",
				$task->name, microtime(true) - $started, $stream->name);
		}
	} catch (Exception $e) {
		++$failed;
		Games_Photo::failTask($task, $e->getMessage());
		// Back to unassigned while attempts remain. A provider having a bad
		// minute should not permanently lose someone's group photo.
		printf("failed %s: %s [%s]\n",
			$task->name, $e->getMessage(), $task->getAttribute('state'));
	}

	if ($limit and ($done + $handed + $failed) >= $limit) {
		break;
	}
} while ($loop or $task);

echo "rendered $done, staged $handed, failed $failed\n";
