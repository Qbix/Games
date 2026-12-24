<?php
/**
 * View for a single composite photo page.
 *
 * Variables: $imageStream, $imageUrl, $caption, $scenarioTitle,
 *            $totalVotes, $voteUp, $galleryUrl, $pageUrl
 */
?>
<div id="content" class="Games_photoPage">
	<div class="Games_photoPage_image">
		<?php if ($imageUrl): ?>
		<img src="<?php echo htmlspecialchars($imageUrl) ?>"
		     alt="<?php echo htmlspecialchars($caption ?: 'Fantasy Group Photo') ?>"
		     class="Games_photoPage_composite" />
		<?php endif; ?>
	</div>

	<div class="Games_photoPage_info">
		<?php if ($caption): ?>
		<h1 class="Games_photoPage_caption"><?php echo htmlspecialchars($caption) ?></h1>
		<?php endif; ?>
		<?php if ($scenarioTitle): ?>
		<p class="Games_photoPage_scenario"><?php echo htmlspecialchars($scenarioTitle) ?></p>
		<?php endif; ?>
	</div>

	<div class="Games_photoPage_actions">
		<button class="Games_photoPage_vote Q_button <?php echo $voteUp ? 'Games_photoPage_voted' : '' ?>"
		        data-stream-name="<?php echo htmlspecialchars($imageStream->name) ?>"
		        data-voted="<?php echo $voteUp ?>">
			<span class="Games_photoPage_voteIcon">♥</span>
			<span class="Games_photoPage_voteCount"><?php echo (int)$totalVotes ?></span>
		</button>

		<div class="Games_photoPage_shareButtons">
			<button class="Games_photoPage_shareNative Q_button"><?php echo Games::text(array('photo', 'Share'), 'Share') ?></button>
			<button class="Games_photoPage_shareWhatsApp Q_button">WhatsApp</button>
			<button class="Games_photoPage_shareTelegram Q_button">Telegram</button>
			<button class="Games_photoPage_copyLink Q_button"><?php echo Games::text(array('photo', 'CopyLink'), 'Copy link') ?></button>
		</div>
	</div>

	<?php if ($galleryUrl): ?>
	<div class="Games_photoPage_gallery">
		<a href="<?php echo htmlspecialchars($galleryUrl) ?>" class="Q_button">
			<?php echo Games::text(array('photo', 'SeeAll'), 'See all photos') ?> →
		</a>
	</div>
	<?php endif; ?>
</div>
