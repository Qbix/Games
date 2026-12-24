(function ($, window, undefined) {

/**
 * Team roster with drag-between-sides.
 *
 * The Streams/participants tool has no filter on participant extras, so this
 * composes Streams/avatar per slot rather than wrapping it. Team membership
 * lives in Streams_Participant.extra['Games/team'] — server-written, publicly
 * readable, which is what teams should be.
 *
 * @class Games teams
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId
 * @param {String} options.streamName
 * @param {Boolean} [options.editable=false] whether to allow dragging
 */
Q.Tool.define("Games/teams", function (options) {
	var tool = this;
	var state = tool.state;

	Q.Streams.retainWith(tool).get(
		state.publisherId, state.streamName,
		function (err) {
			if (err) { return console.warn(err); }
			tool.stream = this;
			tool.stream.onMessage('Streams/changed').set(function () {
				tool.refresh();
			}, tool);
			tool.stream.onMessage('Streams/joined').set(function () {
				tool.refresh();
			}, tool);
			tool.stream.onMessage('Streams/left').set(function () {
				tool.refresh();
			}, tool);
			tool.refresh();
		}
	);
},

{
	publisherId: null,
	streamName: null,
	editable: false,
	onRefresh: new Q.Event(),
	onChanged: new Q.Event()
},

{
	refresh: function () {
		var tool = this;
		var state = tool.state;
		var stream = tool.stream;
		if (!stream) { return; }

		var teams = stream.getAttribute('teams') || {};
		var unassigned = [];

		Q.Streams.Participant.get(
			state.publisherId, state.streamName, null,
			function (err, participants) {
				if (err) { return console.warn(err); }
				var assigned = {};
				Q.each(teams, function (teamId, members) {
					Q.each(members, function (i, userId) { assigned[userId] = true; });
				});
				Q.each(participants, function (userId, p) {
					if (p.state === 'participating' && !assigned[userId]) {
						unassigned.push(userId);
					}
				});

				Q.Template.render('Games/teams', {
					teams: teams,
					unassigned: unassigned,
					editable: state.editable,
					text: tool.text
				}, function (err, html) {
					if (err) { return console.warn(err); }
					Q.Tool.clear(tool.element);
					tool.element.innerHTML = html;
					tool._renderAvatars(teams, unassigned);
					Q.activate(tool.element, function () {
						tool._bindEvents();
						state.onRefresh.handle.call(tool);
					});
				});
			}
		);
	},

	_renderAvatars: function (teams, unassigned) {
		var tool = this;
		function slot(userId, container) {
			var el = Q.Tool.setUpElement('div', 'Streams/avatar', {
				userId: userId,
				icon: 80,
				"short": true
			}, 'p_' + userId, tool.prefix);
			el.setAttribute('data-userId', userId);
			container.appendChild(el);
			Q.activate(el);
		}
		Q.each(teams, function (teamId, members) {
			var container = tool.element.querySelector(
				'.Games_teams_team[data-team="' + teamId + '"] .Games_teams_members'
			);
			if (!container) { return; }
			Q.each(members, function (i, userId) { slot(userId, container); });
		});
		var bench = tool.element.querySelector('.Games_teams_unassigned');
		if (bench) {
			Q.each(unassigned, function (i, userId) { slot(userId, bench); });
		}
	},

	_bindEvents: function () {
		var tool = this;
		var state = tool.state;
		if (!state.editable) { return; }

		$(tool.element).on('click.Games_teams', '.Games_teams_rebalance', function () {
			tool._post({ rebalance: 1 });
		});

		// Tap a player, then tap a team. Simpler than drag on touch, and the
		// server re-validates the gap either way.
		$(tool.element).on('click.Games_teams', '[data-userId]', function () {
			$(tool.element).find('.Games_teams_selected').removeClass('Games_teams_selected');
			$(this).addClass('Games_teams_selected');
			tool.selected = $(this).attr('data-userId');
		});

		$(tool.element).on('click.Games_teams', '.Games_teams_team', function () {
			if (!tool.selected) { return; }
			tool._post({ userId: tool.selected, team: $(this).attr('data-team') });
			tool.selected = null;
		});
	},

	_post: function (fields) {
		var tool = this;
		var state = tool.state;
		Q.req('Games/teams', ['teams'], function (err, res) {
			var msg = Q.firstErrorMessage(err, res && res.errors);
			if (msg) {
				return Q.alert(msg);
			}
			tool.state.onChanged.handle.call(tool, res.slots.teams);
			tool.refresh();
		}, {
			method: 'POST',
			fields: Q.extend({
				publisherId: state.publisherId,
				streamName: state.streamName
			}, fields)
		});
	},

	Q: {
		beforeRemove: function () {
			$(this.element).off('.Games_teams');
		}
	}
});

Q.Template.set('Games/teams',
	'<div class="Games_teams">' +
	'{{#each teams}}' +
	'<div class="Games_teams_team" data-team="{{@key}}">' +
	'<h3 class="Games_teams_name">{{@key}}</h3>' +
	'<div class="Games_teams_members"></div>' +
	'</div>' +
	'{{/each}}' +
	'<div class="Games_teams_bench">' +
	'<h3 class="Games_teams_name">{{text.Unassigned}}</h3>' +
	'<div class="Games_teams_unassigned"></div>' +
	'</div>' +
	'{{#if editable}}' +
	'<button class="Games_teams_rebalance Q_button">{{text.Rebalance}}</button>' +
	'{{/if}}' +
	'</div>'
);

})(window.jQuery, window);
