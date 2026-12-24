(function (Q, $) {

var esc = Q.Games.esc;

/**
 * Interest bingo. The card is made from the event's interests and a square
 * fills when you scan a person who has that interest. Nothing here fills a
 * square: the server reads the scans, and claiming sends the count it finds.
 *
 * @class Games bingo
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId
 * @param {String} options.roundStreamName
 */
Q.Games.activity("Games/bingo", {
	name: 'bingo',

	body: function (round, tool) {
		var t = Q.getObject('activity', tool.text) || {};
		var html = '<div class="Games_activity_prompt">' + esc(round.prompt && round.prompt.text) + '</div>' +
			'<div class="Games_activity_error" role="alert" style="display:none"></div>';
		var card = round.client && round.client.card;
		if (round.phase === 'waiting') {
			return html + '<div class="Games_activity_note Games_activity_waiting">' + esc(t.Waiting || 'Waiting for the organizer to open entries.') + '</div>';
		}
		if (!round.loggedIn) {
			return html + '<div class="Games_activity_note Games_activity_login">' + esc(t.LogIn || 'Log in to take part.') +
				' <button class="Q_button Games_activity_loginButton">' + esc(t.LogInButton || 'Log in') + '</button></div>';
		}
		if (round.client && round.client.error) {
			return html + '<div class="Games_activity_note Games_bingo_error">' + esc(round.client.error) + '</div>';
		}
		if (round.phase === 'over') {
			return html + (round.entries.length ? '<ol class="Games_activity_entries">' + round.entries.map(function (e) {
				return '<li class="Games_activity_entry' + (e.rank === 1 ? ' Games_activity_entry_winner' : '') + (e.mine ? ' Games_activity_entry_mine' : '') + '" data-rank="' + e.rank + '">' +
					'<div class="Games_activity_entryHead"><span class="Games_activity_rank">' + e.rank + '</span>' +
					'<span class="Games_activity_name">' + esc(e.displayName) + '</span>' +
					'<span class="Games_activity_votes">' + (e.content && e.content.squares || 0) + ' ' + esc(t.Squares || 'squares') + '</span></div></li>';
			}).join('') + '</ol>' : '<div class="Games_activity_note">' + esc(t.NoEntries || 'No entries.') + '</div>');
		}
		if (!card) {
			return html;
		}
		var size = Math.round(Math.sqrt(card.length));
		var filled = round.client.filled || {};
		var count = Object.keys(filled).length;
		html += '<div class="Games_bingo_grid" style="grid-template-columns:repeat(' + size + ',1fr)">' + card.map(function (title, i) {
			var who = filled[i];
			return '<div class="Games_bingo_square' + (who ? ' Games_bingo_filled' : '') + '" data-index="' + i + '">' +
				'<span class="Games_bingo_title">' + esc(title) + '</span>' +
				(who ? '<span class="Games_bingo_who">' + esc(who) + '</span>' : '') + '</div>';
		}).join('') + '</div>' +
			'<div class="Games_bingo_actions">' +
			'<span class="Games_bingo_count">' + count + ' / ' + card.length + ' ' + esc(t.Squares || 'squares') + '</span>' +
			'<button type="button" class="Q_button Games_bingo_code">' + esc(t.ShowCode || 'Show my code') + '</button>' +
			'<button type="button" class="Q_button Games_bingo_claim"' + (count ? '' : ' disabled') + '>' + esc(round.mine ? (t.Update || 'Update my claim') : (t.Claim || 'Claim my squares')) + '</button>' +
			'</div>' +
			(round.mine && round.mine.content ? '<div class="Games_bingo_claimed">' + esc((t.Claimed || 'Claimed:') + ' ' + (round.mine.content.squares || 0)) + '</div>' : '') +
			'<div class="Games_bingo_codeBox" style="display:none"></div>';
		return html;
	},

	afterDraw: function (tool, $el) {
		var round = tool.data;
		$el.find('.Games_activity_loginButton').on('click', function () {
			Q.Users.login({onSuccess: function () { tool.refresh(); }});
		});
		$el.find('.Games_bingo_claim').on('click', function () {
			var $b = $(this).prop('disabled', true);
			Q.Games.Round.submit(round, {claimed: true}, function (err) {
				$b.prop('disabled', false);
				if (err) { return tool.showError(err); }
				tool.changed();
			});
		});
		// the code other people scan: a one-use link to the scan page
		$el.find('.Games_bingo_code').on('click', function () {
			var $box = $el.find('.Games_bingo_codeBox');
			Q.req('Games/intent', ['intent'], function (err, res) {
				var msg = Q.firstErrorMessage(err, res && res.errors);
				if (msg) { return tool.showError(msg); }
				var url = Q.url('Games/scan/' + res.slots.intent.token);
				var $qr = $('<div class="Games_bingo_qr"></div>');
				$box.empty().append($qr, $('<a class="Games_bingo_link"></a>').attr('href', url).text(url)).show();
				Q.addScript('{{Q}}/js/qrcode/qrcode.js', function () {
					new QRCode($qr[0], {text: url, width: 200, height: 200, correctLevel: QRCode.CorrectLevel.M});
				});
			}, {method: 'POST', fields: {
				publisherId: round.publisherId,
				streamName: round.hostStreamName,
				scope: 'person'
			}});
		});
	}
});

})(Q, window.jQuery);
