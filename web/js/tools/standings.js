(function ($, window, undefined) {

/**
 * Standings with trajectory.
 *
 * Shows movement, not just rank. "Fourth today, third last time" is what brings
 * somebody back to the next event; a bare number tells them nothing they did not
 * already feel.
 *
 * @class Games standings
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId
 * @param {String} [options.hostStreamName]
 * @param {String} [options.seriesId]
 * @param {Boolean} [options.big=false] projector mode
 */
Q.Tool.define("Games/standings", function (options) {
	var tool = this;
	tool.refresh();
	if (tool.state.hostStreamName) {
		Q.Streams.retainWith(tool).get(
			tool.state.publisherId, tool.state.hostStreamName,
			function (err) {
				if (err) { return; }
				// A round closing is the only thing that moves standings.
				this.onMessage('Games/round/closed').set(function () {
					tool.refresh();
				}, tool);
			}
		);
	}
},

{
	publisherId: null,
	hostStreamName: null,
	seriesId: null,
	limit: 25,
	big: false,
	onRefresh: new Q.Event()
},

{
	refresh: function () {
		var tool = this;
		var state = tool.state;
		Q.req('Games/standings', ['standings'], function (err, res) {
			var msg = Q.firstErrorMessage(err, res && res.errors);
			if (msg) { return console.warn(msg); }
			var rows = res.slots.standings.standings.map(function (r) {
				return Q.extend({}, r, {
					movement: r.change === null ? 'new'
						: (r.change > 0 ? 'up' : (r.change < 0 ? 'down' : 'same')),
					delta: r.change ? Math.abs(r.change) : ''
				});
			});
			Q.Template.render('Games/standings', {
				rows: rows, big: state.big, text: tool.text
			}, function (err, html) {
				if (err) { return console.warn(err); }
				tool.element.innerHTML = html;
				tool.element.classList.toggle('Games_standings_big', !!state.big);
				Q.activate(tool.element, function () {
					state.onRefresh.handle.call(tool, rows);
				});
			});
		}, {
			fields: {
				publisherId: state.publisherId,
				hostStreamName: state.hostStreamName || '',
				seriesId: state.seriesId || '',
				limit: state.limit
			}
		});
	},

	Q: { beforeRemove: function () { $(this.element).off('.Games_standings'); } }
});

Q.Template.set('Games/standings',
	'<table class="Games_standings">' +
	'{{#unless rows.length}}<tr><td class="Games_standings_empty">{{text.standingsEmpty}}</td></tr>{{/unless}}' +
	'{{#each rows}}' +
	'<tr class="Games_standings_row Games_standings_{{movement}}">' +
	'<td class="Games_standings_rank">{{rank}}</td>' +
	'<td class="Games_standings_move" data-movement="{{movement}}">{{delta}}</td>' +
	'<td class="Games_standings_name">{{name}}</td>' +
	'<td class="Games_standings_points">{{points}}</td>' +
	'</tr>' +
	'{{/each}}' +
	'</table>'
);

})(window.jQuery, window);
