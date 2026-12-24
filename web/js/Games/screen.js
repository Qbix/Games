/**
 * Client-side for the projector page (Games/screen).
 *
 * The page is public and nobody is going to log in on the laptop at the back
 * of the room, so this reads the round anonymously. It redraws only the parts
 * that changed, because a wall that flashes every few seconds is unreadable.
 * The timer is the floor; a socket message just makes it sooner.
 */
(function (Q, $) {

Q.page('Games/screen', function () {
	var data = Q.getObject('Games.screen', Q);
	if (!data) { return function () {}; }
	var esc = Q.Games ? Q.Games.esc : function (s) { return String(s); };
	var last = JSON.stringify(data);

	function entryText(entry) {
		var c = entry.content || {};
		return c.text || (c.statements ? c.statements.join(' / ') : '');
	}

	function draw(round) {
		var $page = $('.Games_screenPage');
		$page.attr('data-phase', round.phase);
		$page.find('.Games_screenPage_phase').text(round.phase.charAt(0).toUpperCase() + round.phase.slice(1));
		$page.find('.Games_screenPage_count').text(round.submitted + (round.submitted === 1 ? ' entry in' : ' entries in'));
		var $prompt = $page.find('.Games_screenPage_prompt');
		if (round.prompt && round.prompt.text) {
			if (!$prompt.length) {
				$prompt = $('<div class="Games_screenPage_prompt"></div>').insertBefore($page.find('.Games_screenPage_submissions'));
			}
			$prompt.text(round.prompt.text);
		}
		var revealed = round.phase === 'voting' || round.phase === 'over';
		$page.find('.Games_screenPage_submissions').html(round.entries.map(function (e) {
			return '<div class="Games_screenPage_entry" data-rank="' + e.rank + '"' + (round.phase === 'over' ? ' data-over="1"' : '') + '>' +
				'<div class="Games_screenPage_entryBody"><span class="Games_screenPage_name">' + esc(e.displayName) + '</span>' +
				(revealed && e.content ? '<p class="Games_screenPage_content">' + esc(entryText(e)) + '</p>' : '') + '</div>' +
				(revealed ? '<span class="Games_screenPage_votes">' + (e.voteCount || 0) + ' ♥</span>' : '') + '</div>';
		}).join(''));
	}

	function read() {
		if (document.hidden) { return; }
		Q.req('Games/round', ['round'], function (err, res) {
			if (err || !res || !res.slots || !res.slots.round) { return; }
			var now = JSON.stringify(res.slots.round);
			if (now === last) { return; }
			last = now;
			draw(res.slots.round);
		}, {fields: {publisherId: data.publisherId, roundStreamName: data.streamName, projector: 1}});
	}

	var timer = setInterval(read, 3000);
	return function () {
		clearInterval(timer);
	};
});

})(Q, window.jQuery);
