(function (Q, $) {

var Games = Q.Games;
var esc = Games.esc;

/**
 * One round: where it is in its phases, the game's own tool for what is on
 * the table in that phase, and for a director the one button that moves it
 * on. It reads the round itself, hands it to the game's tool, and redraws
 * when the game's tool says that this person changed something.
 *
 * @class Games round
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId
 * @param {String} options.streamName the round stream, Games/round/{gameId}/{id}
 * @param {Number} [options.pollMs=4000] how often to read it when no message arrives
 */
Q.Tool.define("Games/round", function (options) {
	var tool = this;
	var state = tool.state;
	if (!state.publisherId || !state.streamName) {
		throw new Q.Error("Games/round: publisherId and streamName are required");
	}
	tool.child = null;
	$(tool.element).on('Games_changed.Games_round', function () {
		tool.refresh();
	});
	tool.refresh();
	var timer = setInterval(function () {
		if (!document.body.contains(tool.element)) {
			return clearInterval(timer);
		}
		if (document.hidden || (tool.data && tool.data.phase === 'over')) {
			return;
		}
		tool.refresh();
	}, state.pollMs);
	tool.Q.beforeRemove.set(function () { clearInterval(timer); }, 'Games_round');
	Q.Streams.retainWith(tool).get(state.publisherId, state.streamName, function (err) {
		if (err || !this.onMessage) { return; }
		var stream = this;
		['Games/round/phase', 'Games/round/submitted', 'Games/round/closed'].forEach(function (type) {
			stream.onMessage(type).set(function () { tool.refresh(); }, tool);
		});
	});
},

{
	publisherId: null,
	streamName: null,
	pollMs: 4000,
	onRefresh: new Q.Event()
},

{
	refresh: function () {
		var tool = this;
		var state = tool.state;
		Games.Round.load(state.publisherId, state.streamName, function (err, round) {
			if (err) {
				return tool.showError(err);
			}
			var before = tool.data && tool.data.phase;
			tool.data = round;
			tool.draw();
			if (before && before !== round.phase) {
				// A Games/host around this tool listens, so it can offer the next game once this one is over.
				$(tool.element).trigger('Games_round_phase', [round.phase]);
			}
			Q.handle(state.onRefresh, tool, [round]);
		});
	},

	showError: function (message) {
		var $e = this.$('.Games_round_error');
		if (!$e.length) {
			$e = $('<div class="Games_round_error" role="alert"></div>').prependTo(this.element);
		}
		$e.text(message || '').toggle(!!message);
	},

	draw: function () {
		var tool = this;
		var round = tool.data;
		var t = Q.getObject('round', tool.text || {}) || {};
		var phaseLabels = t.phases || {};
		var $el = $(tool.element);

		if (!tool.$('.Games_round_head').length) {
			$el.addClass('Games_round').html(
				'<div class="Games_round_head">' +
					'<span class="Games_round_game"></span>' +
					'<span class="Games_round_here"></span>' +
				'</div>' +
				'<ol class="Games_round_phases"></ol>' +
				'<div class="Games_round_error" role="alert" style="display:none"></div>' +
				'<div class="Games_round_activity"></div>' +
				'<div class="Games_round_controls"></div>'
			);
		}
		$el.attr('data-phase', round.phase).attr('data-game', round.gameId);
		tool.$('.Games_round_game').text(round.title);
		tool.$('.Games_round_here').text(round.present
			? round.present + ' ' + (t.Here || 'here') : '');

		var shown = round.phases.filter(function (p) {
			return p !== 'grouping' || round.entrant === 'group';
		});
		var at = shown.indexOf(round.phase);
		tool.$('.Games_round_phases').html(shown.map(function (p, i) {
			var cls = 'Games_round_phase' + (p === round.phase ? ' Games_round_phase_current' : (i < at ? ' Games_round_phase_done' : ''));
			return '<li class="' + cls + '" data-phase="' + esc(p) + '">' + esc(phaseLabels[p] || p) + '</li>';
		}).join(''));

		tool.drawActivity();
		tool.drawControls();
	},

	// the game's own tool is made once and handed each new reading
	drawActivity: function () {
		var tool = this;
		var round = tool.data;
		var $slot = tool.$('.Games_round_activity');
		var name = round.tool;
		if (!name || !Q.Tool.defined(name)) {
			$slot.html('<div class="Games_round_missing">' + esc((Q.getObject('round.NoTool', tool.text) || 'This game has no screen on this site.')) + '</div>');
			return;
		}
		if (tool.child) {
			return tool.child.update(round);
		}
		var el = Q.Tool.setUpElement('div', name, {
			publisherId: round.publisherId,
			roundStreamName: round.streamName,
			managed: true
		});
		$slot.empty().append(el);
		Q.activate(el, function () {
			tool.child = Q.Tool.from(el, name);
			tool.child && tool.child.update(tool.data);
		});
	},

	drawControls: function () {
		var tool = this;
		var round = tool.data;
		var t = Q.getObject('round', tool.text || {}) || {};
		var $c = tool.$('.Games_round_controls');
		if (!round.canManage || !round.next) {
			return $c.empty();
		}
		var labels = t.Next || {};
		var action = round.next.action;
		var html = '<button type="button" class="Q_button Games_round_next" data-action="' + esc(action) + '">' +
			esc(labels[action] || action) + '</button>';
		if (round.entrant === 'group' && (round.phase === 'grouping' || round.phase === 'waiting')) {
			html += '<label class="Games_round_size">' + esc(t.GroupSize || 'Group size') +
				' <input type="number" class="Games_round_sizeInput" min="2" max="12" value="' + (tool.groupSize || round.groupSize) + '"></label>';
			if (round.phase === 'grouping') {
				html += '<button type="button" class="Q_button Games_round_regroup">' + esc(t.Regroup || 'Make new groups') + '</button>';
			}
		}
		html += '<span class="Games_round_count">' + esc(round.submitted + ' ' + (t.EntriesIn || 'entries in')) + '</span>';
		$c.html(html);
		$c.find('.Games_round_next').on('click', function () {
			tool.act(action, $(this));
		});
		$c.find('.Games_round_regroup').on('click', function () {
			tool.act('reshuffle', $(this));
		});
		// Typed, not only committed: the round redraws every few seconds and must not put the old number back.
		$c.find('.Games_round_sizeInput').on('input change', function () {
			tool.groupSize = parseInt(this.value, 10) || tool.groupSize;
		});
	},

	act: function (action, $button) {
		var tool = this;
		var extra = {};
		if (action === 'reshuffle') {
			extra.size = parseInt(tool.$('.Games_round_sizeInput').val(), 10) || tool.data.groupSize;
		}
		$button.prop('disabled', true);
		Games.Round.play(tool.data, action, extra, function (err) {
			$button.prop('disabled', false);
			if (err) {
				return tool.showError(err);
			}
			tool.showError('');
			tool.refresh();
		});
	},

	Q: {
		beforeRemove: function () {
			$(this.element).off('.Games_round');
		}
	}
});

})(Q, window.jQuery);
