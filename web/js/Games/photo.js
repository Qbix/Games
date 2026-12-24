/**
 * Client-side for the Games/photo page (one composite photo, public).
 *
 * Reads its data from Q.getObject('Games.photo') set by the response handler,
 * wires up voting, sharing, and the gallery link.
 */
(function ($, window, undefined) {

Q.page('Games/photo', function () {
	var data = Q.getObject('Games.photo', Q);
	if (!data) { return function () {}; }

	// ── Voting ──────────────────────────────────────────────────────────

	$('.Games_photoPage_vote').on(Q.Pointer.fastclick, function () {
		var $btn = $(this);
		if (!Q.Users.loggedInUserId()) {
			Q.Users.login({
				onSuccess: function () { $btn.trigger(Q.Pointer.fastclick); }
			});
			return;
		}
		var voted = parseInt($btn.attr('data-voted'), 10);
		var newValue = voted ? 0 : 1;
		$btn.addClass('Q_working');

		Q.req('Games/photoVote', ['result'], function (err, res) {
			$btn.removeClass('Q_working');
			var msg = Q.firstErrorMessage(err, res && res.errors);
			if (msg) { return Q.alert(msg); }
			var r = res.slots.result;
			$btn.attr('data-voted', r.myVote);
			$btn.toggleClass('Games_photoPage_voted', !!r.myVote);
			$btn.find('.Games_photoPage_voteCount').text(r.totalVotes);
		}, {
			method: 'POST',
			fields: {
				publisherId: data.publisherId,
				imageStreamName: data.imageStreamName,
				value: newValue
			}
		});
	});

	// ── Sharing ─────────────────────────────────────────────────────────

	function shareNative() {
		if (!navigator.share) {
			copyText(data.shareUrl);
			return;
		}
		fetch(data.imageUrl).then(function (r) { return r.blob(); }).then(function (blob) {
			var file = new File([blob], 'fantasy-photo.png', { type: blob.type });
			var shareData = { title: data.shareTitle, url: data.shareUrl };
			if (navigator.canShare && navigator.canShare({ files: [file] })) {
				shareData.files = [file];
			}
			navigator.share(shareData).catch(function () {});
		}).catch(function () {
			navigator.share({ title: data.shareTitle, url: data.shareUrl }).catch(function () {});
		});
	}

	function copyText(text) {
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text);
		} else {
			var ta = document.createElement('textarea');
			ta.value = text;
			ta.style.position = 'fixed';
			ta.style.left = '-9999px';
			document.body.appendChild(ta);
			ta.select();
			document.execCommand('copy');
			document.body.removeChild(ta);
		}
	}

	$('.Games_photoPage_shareNative').on(Q.Pointer.fastclick, shareNative);

	$('.Games_photoPage_shareWhatsApp').on(Q.Pointer.fastclick, function () {
		var text = data.shareTitle + ' ' + data.shareUrl;
		window.open('https://api.whatsapp.com/send?text=' + encodeURIComponent(text));
	});

	$('.Games_photoPage_shareTelegram').on(Q.Pointer.fastclick, function () {
		window.open('https://t.me/share/url?url='
			+ encodeURIComponent(data.shareUrl)
			+ '&text=' + encodeURIComponent(data.shareTitle));
	});

	$('.Games_photoPage_copyLink').on(Q.Pointer.fastclick, function () {
		var $btn = $(this);
		copyText(data.shareUrl);
		var orig = $btn.text();
		$btn.text('Copied!');
		setTimeout(function () { $btn.text(orig); }, 1500);
	});

	return function () {
		$('.Games_photoPage_vote').off(Q.Pointer.fastclick);
		$('.Games_photoPage_shareNative').off(Q.Pointer.fastclick);
		$('.Games_photoPage_shareWhatsApp').off(Q.Pointer.fastclick);
		$('.Games_photoPage_shareTelegram').off(Q.Pointer.fastclick);
		$('.Games_photoPage_copyLink').off(Q.Pointer.fastclick);
	};
});

})(window.jQuery, window);
