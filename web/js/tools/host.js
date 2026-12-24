(function (Q, $) {

var Games = Q.Games;
var esc = Games.esc;

/**
 * The Games card of a host stream, which is usually an event. It shows the
 * round that is running, and for a director the games that can be opened. A
 * person who has nothing to see and cannot start anything gets an empty
 * element, so an event with no games looks the same as before.
 *
 * @class Games host
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId the host's publisher
 * @param {String} options.hostStreamName for a Calendars event, Calendars/event/{id}
 * @param {Boolean} [options.full=false] the page for the event, which says so when there is nothing yet
 * @param {Number} [options.pollMs=8000] how often to look for a round somebody else opened
 * @param {Number} [options.pastShown=3] how many earlier rounds to list on the card (the event's Games page lists all)
 */
Q.Tool.define("Games/host", function (options) {
	var tool = this;
	var state = tool.state;
	if (!state.publisherId || !state.hostStreamName) {
		throw new Q.Error("Games/host: publisherId and hostStreamName are required");
	}
	tool.signature = null;
	$(tool.element).on('Games_round_phase.Games_host', function () {
		tool.refresh();
	});
	tool.refresh();
	var timer = setInterval(function () {
		if (!document.body.contains(tool.element)) {
			return clearInterval(timer);
		}
		if (!document.hidden) {
			tool.refresh();
		}
	}, state.pollMs);
	tool.Q.beforeRemove.set(function () { clearInterval(timer); }, 'Games_host');
	Q.Streams.retainWith(tool).get(state.publisherId, state.hostStreamName, function (err) {
		if (err || !this.onMessage) { return; }
		this.onMessage('Games/rounds/opened').set(function () { tool.refresh(); }, tool);
	});
},

{
	publisherId: null,
	hostStreamName: null,
	full: false,
	pollMs: 8000,
	pastShown: 3,
	onRefresh: new Q.Event()
},

{
	refresh: function () {
		var tool = this;
		var state = tool.state;
		Q.req('Games/host', ['host'], function (err, res) {
			var msg = Q.firstErrorMessage(err, res && res.errors);
			if (msg) {
				return console.warn('Games/host: ' + msg);
			}
			tool.data = res.slots.host;
			tool.draw();
			Q.handle(state.onRefresh, tool, [tool.data]);
		}, {fields: {publisherId: state.publisherId, hostStreamName: state.hostStreamName}});
	},

	showError: function (message) {
		var $e = this.$('.Games_host_error');
		$e.text(message || '').toggle(!!message);
	},

	draw: function () {
		var tool = this;
		var data = tool.data;
		var state = tool.state;
		var t = Q.getObject('host', tool.text || {}) || {};
		var $el = $(tool.element);

		// Redraw only when what is on the card changed. The round inside has
		// its own timer, and rebuilding it every few seconds would throw away
		// whatever somebody is typing into it.
		var current = null;
		data.rounds.forEach(function (r) {
			if (r.streamName === data.current) {
				current = r;
			}
		});
		// A round that has closed stays on the card for a while so everybody can read the results,
		// and the organizer can open the next one under it.
		var currentOver = !!(current && current.phase === 'over');
		var past = data.rounds.filter(function (r) { return r.streamName !== data.current; });
		var signature = JSON.stringify([
			data.canManage, data.current, currentOver,
			past.map(function (r) { return [r.streamName, r.phase]; })
		]);
		if (signature === tool.signature) {
			return;
		}
		tool.signature = signature;

		var empty = !data.rounds.length && !data.canManage;
		$el.toggleClass('Games_host_empty', empty && !state.full).addClass('Games_host');
		if (empty) {
			return $el.html(state.full
				? '<p class="Games_host_none">' + esc(t.None || 'No games have been played here yet.') + '</p>'
				: '');
		}

		// The round tool stays when only what is around it changed (a closed round gains the open-a-round
		// controls), because rebuilding it would blank the results while it loads again.
		var $keep = null;
		if (data.current && tool.currentName === data.current) {
			$keep = $el.find('.Games_host_current').first().detach();
		}
		tool.currentName = data.current;

		var html = '<div class="Games_host_error" role="alert" style="display:none"></div>';
		html += '<div class="Games_host_title">' + esc(t.Title || 'Games') + '</div>';
		if (data.current) {
			html += '<div class="Games_host_current"></div>';
		}
		if (data.canManage && data.games.length && (!data.current || currentOver)) {
			html += '<div class="Games_host_open">' +
				'<select class="Games_host_game" aria-label="' + esc(t.PickGame || 'Pick a game') + '">' +
				data.games.map(function (g) {
					return '<option value="' + esc(g.gameId) + '">' + esc(g.title) + '</option>';
				}).join('') + '</select>' +
				'<button type="button" class="Q_button Games_host_openButton">' + esc(t.Open || 'Open a round') + '</button>' +
				'</div>';
		} else if (data.canManage && !data.games.length) {
			html += '<p class="Games_host_none">' + esc(t.NoGames || 'No games are installed.') + '</p>';
		}

		// The card shows the latest few; the event's Games page lists them all.
		var shown = state.full ? past : past.slice(0, state.pastShown);
		if (shown.length) {
			html += '<div class="Games_host_pastTitle">' + esc(t.Earlier || 'Earlier rounds') + '</div><ul class="Games_host_past">' +
				shown.map(function (r) {
					return '<li class="Games_host_pastItem" data-phase="' + esc(r.phase) + '">' +
						'<a href="' + esc(r.url) + '"><span class="Games_host_pastGame">' + esc(r.title) + '</span>' +
						(r.prompt ? '<span class="Games_host_pastPrompt">' + esc(r.prompt) + '</span>' : '') + '</a></li>';
				}).join('') + '</ul>';
		}

		html += '<div class="Games_host_links">' +
			'<a class="Games_host_link Games_host_standings" href="' + esc(data.urls.standings) + '">' + esc(t.Standings || 'Standings') + '</a>' +
			'<a class="Games_host_link Games_host_gallery" href="' + esc(data.urls.gallery) + '">' + esc(t.Photos || 'Photos') + '</a>' +
			(data.current ? '<a class="Games_host_link Games_host_screen" target="_blank" href="' +
				esc(Q.url('Games/screen/' + data.publisherId + '/' + data.current.split('/').pop())) + '">' + esc(t.Projector || 'Projector') + '</a>' : '') +
			(state.full ? '' : '<a class="Games_host_link Games_host_page" href="' + esc(data.urls.event) + '">' + esc(t.AllGames || 'All games') + '</a>') +
			'</div>';

		$el.html(html);

		if ($keep) {
			$el.find('.Games_host_current').first().replaceWith($keep);
		} else if (data.current) {
			var el = Q.Tool.setUpElement('div', 'Games/round', {
				publisherId: data.publisherId,
				streamName: data.current
			});
			$el.find('.Games_host_current').append(el);
			Q.activate(el);
		}
		$el.find('.Games_host_openButton').on('click', function () {
			var $b = $(this).prop('disabled', true);
			Q.req('Games/play', ['round'], function (err, res) {
				$b.prop('disabled', false);
				var msg = Q.firstErrorMessage(err, res && res.errors);
				if (msg) {
					return tool.showError(msg);
				}
				tool.refresh();
			}, {method: 'POST', fields: {
				publisherId: data.publisherId,
				hostStreamName: data.hostStreamName,
				action: 'open',
				gameId: $el.find('.Games_host_game').val()
			}});
		});
	},

	Q: {
		beforeRemove: function () {
			$(this.element).off('.Games_host');
		}
	}
});

})(Q, window.jQuery);
