<?php
/**
 * View for the bracket page.
 *
 * Variables: $stream, $publisherId, $big
 */
?>
<div id="content" class="Games_bracketPage<?php echo $big ? ' Games_bracketPage_big' : '' ?>">
	<h1 class="Games_bracketPage_title"><?php echo htmlspecialchars($stream->title) ?></h1>
	<?php echo Q::tool('Games/bracket', array(
		'publisherId' => $publisherId,
		'streamName' => $stream->name,
		'big' => $big
	)) ?>
</div>
