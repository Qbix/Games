<?php
/**
 * View for one round's page.
 *
 * Variables: $state, $title, $publisherId, $roundStreamName
 */
$hostId = $state['hostStreamName'] ? Games_Round::idOf($state['hostStreamName']) : '';
?>
<div id="content" class="Games_roundPage">
	<h1 class="Games_roundPage_title"><?php echo htmlspecialchars($title) ?></h1>
	<?php echo Q::tool('Games/round', array(
		'publisherId' => $publisherId,
		'streamName' => $roundStreamName
	)) ?>
	<div class="Games_roundPage_links">
		<a href="<?php echo htmlspecialchars($state['urls']['screen']) ?>" class="Games_roundPage_screen">
			<?php echo Games::text(array('round', 'Projector'), 'Open on the projector') ?>
		</a>
		<?php if ($hostId): ?>
		<a href="<?php echo htmlspecialchars(Games::url('event', array('publisherId' => $publisherId, 'hostId' => $hostId))) ?>" class="Games_roundPage_event">
			<?php echo Games::text(array('round', 'BackToEvent'), 'Everything at this event') ?>
		</a>
		<?php endif; ?>
	</div>
</div>
