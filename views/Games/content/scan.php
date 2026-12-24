<?php
/**
 * View for the page behind a person's code.
 *
 * Variables: $token, $valid, $who
 */
?>
<div id="content" class="Games_scanPage">
	<?php if ($valid): ?>
	<?php echo Q::tool('Games/scan', array('token' => $token, 'name' => $who)) ?>
	<?php else: ?>
	<p class="Games_scanPage_expired"><?php echo Games::text(array('scan', 'Expired'), 'This code has expired. Ask them to show a new one.') ?></p>
	<?php endif; ?>
</div>
