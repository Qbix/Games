<?php
/**
 * View for the big-screen projector page.
 *
 * Variables: $roundStream, $gameId, $phase, $exported, $revealed, $prompt, $submitted
 */
?>
<div id="content" class="Games_screenPage" data-phase="<?php echo htmlspecialchars($phase) ?>">
	<div class="Games_screenPage_head">
		<span class="Games_screenPage_phase"><?php echo htmlspecialchars(ucfirst($phase)) ?></span>
		<span class="Games_screenPage_count"><?php echo (int)$submitted ?> <?php echo $submitted === 1 ? 'entry in' : 'entries in' ?></span>
	</div>
	<?php if (!empty($prompt['text'])): ?>
	<div class="Games_screenPage_prompt"><?php echo htmlspecialchars($prompt['text']) ?></div>
	<?php endif; ?>

	<div class="Games_screenPage_submissions">
		<?php foreach ($exported as $entry): ?>
		<div class="Games_screenPage_entry" data-rank="<?php echo (int)$entry['rank'] ?>"<?php echo $phase === 'over' ? ' data-over="1"' : '' ?>>
			<?php if (!empty($entry['icon'])): ?>
			<img src="<?php echo htmlspecialchars($entry['icon']) ?>"
			     class="Games_screenPage_icon" />
			<?php endif; ?>
			<div class="Games_screenPage_entryBody">
				<span class="Games_screenPage_name">
					<?php echo htmlspecialchars($entry['displayName']) ?>
				</span>
				<?php if ($revealed && !empty($entry['content'])): ?>
				<p class="Games_screenPage_content">
					<?php
						$content = is_array($entry['content']) ? $entry['content'] : json_decode($entry['content'], true);
						echo htmlspecialchars(Q::ifset($content, 'text', '') ?: implode(' / ', (array)Q::ifset($content, 'statements', array())));
					?>
				</p>
				<?php endif; ?>
			</div>
			<?php if ($phase === 'voting' || $phase === 'over'): ?>
			<span class="Games_screenPage_votes">
				<?php echo (int)Q::ifset($entry, 'voteCount', 0) ?> ♥
			</span>
			<?php endif; ?>
		</div>
		<?php endforeach; ?>
	</div>
</div>
