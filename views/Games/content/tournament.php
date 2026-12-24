<?php
/**
 * View for one tournament.
 *
 * Variables: $stream, $info, $publisherId
 */
?>
<div id="content" class="Games_tournamentPage" data-state="<?php echo htmlspecialchars($info['state']) ?>">
	<h1 class="Games_tournamentPage_title"><?php echo htmlspecialchars($stream->title) ?></h1>
	<p class="Games_tournamentPage_meta">
		<span class="Games_tournamentPage_format"><?php echo htmlspecialchars($info['format']) ?></span>
		<span class="Games_tournamentPage_state"><?php echo htmlspecialchars($info['state']) ?></span>
		<span class="Games_tournamentPage_count"><?php echo (int)$info['entrants'] ?><?php echo $info['entrantsMax'] ? ' / ' . (int)$info['entrantsMax'] : '' ?> <?php echo Games::text(array('tournaments', 'Entered'), 'entered') ?></span>
	</p>
	<?php if ($info['state'] === 'open' and !$info['team']): ?>
	<div class="Games_tournamentPage_actions">
		<button class="Q_button Games_tournamentPage_enter"<?php echo $info['entered'] ? ' style="display:none"' : '' ?>>
			<?php echo Games::text(array('Enter'), 'Enter') ?>
		</button>
		<button class="Q_button Games_tournamentPage_withdraw"<?php echo $info['entered'] ? '' : ' style="display:none"' ?>>
			<?php echo Games::text(array('Withdraw'), 'Withdraw') ?>
		</button>
		<?php if ($info['canManage']): ?>
		<button class="Q_button Games_tournamentPage_start">
			<?php echo Games::text(array('tournaments', 'Start'), 'Start the tournament') ?>
		</button>
		<?php endif; ?>
	</div>
	<?php endif; ?>
	<?php echo Q::tool('Games/bracket', array(
		'publisherId' => $publisherId,
		'streamName' => $stream->name
	)) ?>
</div>
