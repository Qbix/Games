(function ($, window, undefined) {

/**
 * A tournament bracket, live.
 *
 * Renders rounds as columns and pairings as cells, and updates in place from
 * Games/tournament/round messages rather than reloading. On a projector it is
 * left running for hours, so a full re-render on every result would be visible
 * from the back of the room.
 *
 * Works for every format, because a format only decides who is paired — the
 * bracket is always rounds of pairings. Swiss and round robin come out as a
 * grid rather than a tree, which is what they are.
 *
 * @class Games bracket
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId
 * @param {String} options.streamName the tournament stream
 * @param {Boolean} [options.big=false] projector mode: larger, no interaction
 */
Q.Tool.define("Games/bracket", function (options) {
	var tool = this;
	var state = tool.state;

	Q.Streams.retainWith(tool).get(
		state.publisherId, state.streamName,
		function (err) {
			if (err) { return console.warn(err); }
			tool.stream = this;
			tool.stream.onMessage('Games/tournament/round').set(function (msg) {
				var inst = JSON.parse(msg.instructions || '{}');
				tool.applyRound(inst);
			}, tool);
			tool.stream.onMessage('Games/tournament/ended').set(function (msg) {
				tool.element.classList.add('Games_bracket_over');
				tool.refresh();
			}, tool);
			tool.refresh();
		}
	);
},

{
	publisherId: null,
	streamName: null,
	big: false,
	onRefresh: new Q.Event(),
	onRound: new Q.Event()
},

{
	refresh: function () {
		var tool = this;
		var state = tool.state;
		Q.req('Games/bracket', ['bracket'], function (err, res) {
			var msg = Q.firstErrorMessage(err, res && res.errors);
			if (msg) { return console.warn(msg); }
			tool.data = res.slots.bracket;
			Q.Template.render('Games/bracket', {
				rounds: tool.data.rounds,
				format: tool.data.format,
				big: state.big,
				text: tool.text
			}, function (err, html) {
				if (err) { return console.warn(err); }
				tool.element.innerHTML = html;
				tool.element.classList.toggle('Games_bracket_big', !!state.big);
				Q.activate(tool.element, function () {
					state.onRefresh.handle.call(tool, tool.data);
				});
			});
		}, {
			fields: {
				publisherId: state.publisherId,
				streamName: state.streamName
			}
		});
	},

	/**
	 * Patch one round in place. A projector left running for hours should not
	 * flash the whole bracket every time somebody finishes a game.
	 */
	applyRound: function (instructions) {
		var tool = this;
		var ordinal = instructions.ordinal;
		var $round = tool.$('.Games_bracket_round[data-ordinal="' + ordinal + '"]');
		if (!$round.length) {
			return tool.refresh(); // a round we have never drawn; redraw it all
		}
		$round.attr('data-state', instructions.state || 'playing');
		(instructions.advanced || []).forEach(function (id) {
			tool.$('[data-entrant="' + id + '"]').addClass('Games_bracket_advanced');
		});
		(instructions.eliminated || []).forEach(function (id) {
			tool.$('[data-entrant="' + id + '"]').addClass('Games_bracket_out');
		});
		tool.state.onRound.handle.call(tool, instructions);
	},

	Q: { beforeRemove: function () { $(this.element).off('.Games_bracket'); } }
});

Q.Template.set('Games/bracket',
	'<div class="Games_bracket Games_bracket_{{format}}">' +
	'{{#each rounds}}' +
	'<div class="Games_bracket_round" data-ordinal="{{ordinal}}" data-state="{{state}}">' +
	'<h3 class="Games_bracket_roundTitle">{{title}}</h3>' +
	'{{#each pairings}}' +
	'<div class="Games_bracket_pairing{{#if bye}} Games_bracket_bye{{/if}}">' +
	'<div class="Games_bracket_side" data-entrant="{{a.id}}">' +
	'<span class="Games_bracket_seed">{{a.seed}}</span>' +
	'<span class="Games_bracket_name">{{a.name}}</span>' +
	'<span class="Games_bracket_score">{{a.score}}</span>' +
	'</div>' +
	'{{#if b.id}}' +
	'<div class="Games_bracket_side" data-entrant="{{b.id}}">' +
	'<span class="Games_bracket_seed">{{b.seed}}</span>' +
	'<span class="Games_bracket_name">{{b.name}}</span>' +
	'<span class="Games_bracket_score">{{b.score}}</span>' +
	'</div>' +
	'{{else}}<div class="Games_bracket_side Games_bracket_byeLabel">{{../../text.Bye}}</div>{{/if}}' +
	'</div>' +
	'{{/each}}' +
	'</div>' +
	'{{/each}}' +
	'</div>'
);

})(window.jQuery, window);
