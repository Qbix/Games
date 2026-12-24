<?php
/**
 * View for the consent page of an event.
 *
 * Variables: $host, $current
 */
$state = $current ? $current['state'] : 'none';
?>
<div id="content" class="Games_consentPage" data-state="<?php echo htmlspecialchars($state) ?>">
	<h1 class="Games_consentPage_title"><?php echo htmlspecialchars($host->title) ?></h1>
	<p class="Games_consentPage_intro">
		<?php echo Games::text(array('consent', 'Intro'), 'The group photos at this event are made from the people who take part. Say here whether you may appear in them, and in what kind of scene.') ?>
	</p>
	<p class="Games_consentPage_status">
		<?php echo Games::text(array('consent', 'Status'), 'Your answer:') ?>
		<strong class="Games_consentPage_state"><?php echo htmlspecialchars($state) ?></strong>
	</p>
	<label class="Games_consentPage_field">
		<span><?php echo Games::text(array('consent', 'Prompt'), 'Only in scenes about (leave empty for any scene)') ?></span>
		<input type="text" class="Games_consentPage_prompt" maxlength="200"
		       value="<?php echo htmlspecialchars($current ? $current['requirePrompt'] : '') ?>">
	</label>
	<div class="Games_consentPage_actions">
		<button class="Q_button Games_consentPage_allow"><?php echo Games::text(array('consent', 'Allow'), 'I may appear') ?></button>
		<button class="Q_button Games_consentPage_pause"><?php echo Games::text(array('consent', 'Pause'), 'Pause') ?></button>
		<button class="Q_button Games_consentPage_withdraw"><?php echo Games::text(array('consent', 'Withdraw'), 'Withdraw') ?></button>
	</div>
</div>
