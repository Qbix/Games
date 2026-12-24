/**
 * Client-side for the Games/gallery page (grid of composite photos).
 *
 * Reads its data from Q.getObject('Games.gallery') set by the response handler,
 * wires up the gallery share button.
 */
(function ($, window, undefined) {

Q.page('Games/gallery', function () {
	var data = Q.getObject('Games.gallery', Q);
	if (!data) { return function () {}; }

	$('.Games_galleryPage_shareNative').on(Q.Pointer.fastclick, function () {
		if (navigator.share) {
			navigator.share({
				title: data.shareTitle,
				url: data.shareUrl
			}).catch(function () {});
		} else {
			// Fallback: copy
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(data.shareUrl);
			}
			var $btn = $(this);
			var orig = $btn.text();
			$btn.text('Copied!');
			setTimeout(function () { $btn.text(orig); }, 1500);
		}
	});

	return function () {
		$('.Games_galleryPage_shareNative').off(Q.Pointer.fastclick);
	};
});

})(window.jQuery, window);
