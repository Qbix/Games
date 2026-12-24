<?php
/**
 * View for the list of tournaments.
 *
 * Variables: $tournaments
 */
?>
<div id="content" class="Games_tournamentsPage">
	<h1 class="Games_tournamentsPage_title"><?php echo Games::text(array('tournaments', 'Title'), 'Tournaments') ?></h1>
	<?php if (empty($tournaments)): ?>
	<p class="Games_tournamentsPage_empty"><?php echo Games::text(array('tournaments', 'Empty'), 'No tournaments yet.') ?></p>
	<?php else: ?>
	<div class="Games_tournamentsPage_list">
		<?php foreach ($tournaments as $t): ?>
		<a class="Games_tournamentsPage_item" href="<?php echo htmlspecialchars($t['url']) ?>" data-state="<?php echo htmlspecialchars($t['state']) ?>">
			<span class="Games_tournamentsPage_name"><?php echo htmlspecialchars($t['title']) ?></span>
			<span class="Games_tournamentsPage_meta">
				<?php echo htmlspecialchars($t['format']) ?> · <?php echo (int)$t['entrants'] ?> <?php echo Games::text(array('tournaments', 'Entered'), 'entered') ?>
			</span>
			<span class="Games_tournamentsPage_state"><?php echo htmlspecialchars($t['state']) ?></span>
		</a>
		<?php endforeach; ?>
	</div>
	<?php endif; ?>
</div>
