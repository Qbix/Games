<?php
/**
 * View for the gallery of composite photos.
 *
 * Variables: $publisherId, $photos, $title, $pageUrl
 */
?>
<div id="content" class="Games_galleryPage">
	<div class="Games_galleryPage_header">
		<h1 class="Games_galleryPage_title"><?php echo htmlspecialchars($title) ?></h1>
		<div class="Games_galleryPage_shareHeader">
			<button class="Games_galleryPage_shareNative Q_button"><?php echo Games::text(array('gallery', 'ShareGallery'), 'Share gallery') ?></button>
		</div>
	</div>

	<?php if (empty($photos)): ?>
	<div class="Games_galleryPage_empty">
		<p><?php echo Games::text(array('gallery', 'Empty'), 'No photos yet — take a group photo to get started!') ?></p>
	</div>
	<?php else: ?>
	<div class="Games_galleryPage_grid">
		<?php foreach ($photos as $photo): ?>
		<a href="<?php echo htmlspecialchars($photo['photoUrl']) ?>"
		   class="Games_galleryPage_card">
			<div class="Games_galleryPage_thumb">
				<img src="<?php echo htmlspecialchars($photo['thumbUrl']) ?>"
				     alt="<?php echo htmlspecialchars($photo['caption'] ?: 'Fantasy Photo') ?>"
				     loading="lazy" />
			</div>
			<div class="Games_galleryPage_meta">
				<?php if ($photo['caption']): ?>
				<p class="Games_galleryPage_caption"><?php echo htmlspecialchars($photo['caption']) ?></p>
				<?php endif; ?>
				<span class="Games_galleryPage_votes">
					<span class="Games_galleryPage_voteIcon">♥</span>
					<?php echo (int)$photo['votes'] ?>
				</span>
			</div>
		</a>
		<?php endforeach; ?>
	</div>
	<?php endif; ?>
</div>
