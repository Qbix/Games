<?php
/**
 * View for one table of a match game.
 *
 * Variables: $stream, $publisherId, $config
 */
?>
<div id="content" class="Games_gamePage">
	<h1 class="Games_gamePage_title"><?php echo htmlspecialchars($stream->title) ?></h1>
	<?php echo Q::tool('Games/board', array(
		'publisherId' => $publisherId,
		'streamName' => $stream->name
	)) ?>
</div>
