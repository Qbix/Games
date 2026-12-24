<?php
/**
 * View for the Games page of one event.
 *
 * Variables: $host, $publisherId
 */
?>
<div id="content" class="Games_eventPage">
	<h1 class="Games_eventPage_title"><?php echo htmlspecialchars($host->title) ?></h1>
	<?php echo Q::tool('Games/host', array(
		'publisherId' => $publisherId,
		'hostStreamName' => $host->name,
		'full' => true
	)) ?>
</div>
