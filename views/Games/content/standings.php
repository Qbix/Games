<?php
/**
 * View for the standings page.
 *
 * Variables: $host, $publisherId, $big
 */
?>
<div id="content" class="Games_standingsPage<?php echo $big ? ' Games_standingsPage_big' : '' ?>">
	<h1 class="Games_standingsPage_title"><?php echo htmlspecialchars($host->title) ?></h1>
	<?php echo Q::tool('Games/standings', array(
		'publisherId' => $publisherId,
		'hostStreamName' => $host->name,
		'big' => $big
	)) ?>
</div>
