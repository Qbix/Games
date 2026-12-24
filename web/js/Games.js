/**
 * Games plugin tool registration, and the helpers the round tools share.
 *
 * Sub-plugins register their own board tools in their own {Plugin}.js and
 * point Games/games/{gameId}/tool at them. Nothing here needs to change when
 * a game is added.
 */
(function (Q, $) {

Q.Tool.define({
	"Games/board": {
		js: "{{Games}}/js/tools/board.js",
		css: "{{Games}}/css/tools/board.css",
		text: ["Games/content"]
	},
	"Games/teams": {
		js: "{{Games}}/js/tools/teams.js",
		css: "{{Games}}/css/tools/teams.css",
		text: ["Games/content"]
	},
	"Games/photo": {
		js: "{{Games}}/js/tools/photo.js",
		css: "{{Games}}/css/tools/photo.css",
		text: ["Games/content"]
	},
	"Games/bracket": {
		js: "{{Games}}/js/tools/bracket.js",
		css: "{{Games}}/css/tools/bracket.css",
		text: ["Games/content"]
	},
	"Games/standings": {
		js: "{{Games}}/js/tools/standings.js",
		css: "{{Games}}/css/tools/standings.css",
		text: ["Games/content"]
	},
	"Games/lobby": {
		js: "{{Games}}/js/tools/lobby.js",
		css: "{{Games}}/css/tools/lobby.css",
		text: ["Games/content"]
	},
	"Games/host": {
		js: "{{Games}}/js/tools/host.js",
		css: "{{Games}}/css/tools/host.css",
		text: ["Games/content"]
	},
	"Games/round": {
		js: "{{Games}}/js/tools/round.js",
		css: "{{Games}}/css/tools/round.css",
		text: ["Games/content"]
	},
	"Games/scan": {
		js: "{{Games}}/js/tools/scan.js",
		css: "{{Games}}/css/tools/scan.css",
		text: ["Games/content"]
	},
	"Games/caption": {
		js: "{{Games}}/js/tools/caption.js",
		css: "{{Games}}/css/tools/activity.css",
		text: ["Games/content"]
	},
	"Games/duel": {
		js: "{{Games}}/js/tools/duel.js",
		css: "{{Games}}/css/tools/activity.css",
		text: ["Games/content"]
	},
	"Games/twoTruths": {
		js: "{{Games}}/js/tools/twoTruths.js",
		css: "{{Games}}/css/tools/activity.css",
		text: ["Games/content"]
	},
	"Games/bingo": {
		js: "{{Games}}/js/tools/bingo.js",
		css: "{{Games}}/css/tools/activity.css",
		text: ["Games/content"]
	}
});

/**
 * What the round tools share: reading a round, and the three things a person
 * or a director does to one.
 *
 * @class Games.Round
 */
var Games = Q.Games = Q.plugins.Games = Q.Games || {};

Games.esc = function (s) {
	return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
		return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
	});
};

Games.Round = {

	/**
	 * Read a round as this viewer may see it.
	 * @method load
	 * @param {String} publisherId
	 * @param {String} streamName the round stream
	 * @param {Function} callback (errorMessage, round)
	 */
	load: function (publisherId, streamName, callback) {
		Q.req('Games/round', ['round'], function (err, res) {
			var msg = Q.firstErrorMessage(err, res && res.errors);
			callback(msg || null, !msg && res && res.slots ? res.slots.round : null);
		}, {fields: {publisherId: publisherId, roundStreamName: streamName}});
	},

	/**
	 * Enter the round. For a group game the entry is the group's.
	 * @method submit
	 */
	submit: function (round, content, callback) {
		var fields = {
			publisherId: round.publisherId,
			roundStreamName: round.streamName,
			content: JSON.stringify(content)
		};
		if (round.entrant === 'group') {
			fields.asGroup = 1;
		}
		Q.req('Games/submit', ['submission'], function (err, res) {
			var msg = Q.firstErrorMessage(err, res && res.errors);
			callback(msg || null, !msg && res && res.slots ? res.slots.submission : null);
		}, {method: 'POST', fields: fields});
	},

	/**
	 * Vote for an entry. Voting again for the same entry replaces the vote.
	 * @method vote
	 */
	vote: function (round, submissionId, value, callback) {
		Q.req('Games/vote', ['result'], function (err, res) {
			var msg = Q.firstErrorMessage(err, res && res.errors);
			callback(msg || null, !msg && res && res.slots ? res.slots.result : null);
		}, {method: 'POST', fields: {
			publisherId: round.publisherId,
			roundStreamName: round.streamName,
			submissionId: submissionId,
			value: value == null ? 1 : value
		}});
	},

	/**
	 * What a director does: open the round, make groups, advance, close.
	 * @method play
	 * @param {Object} round
	 * @param {String} action reshuffle, submitting, voting, close
	 * @param {Object} [extra] size, for reshuffle
	 */
	play: function (round, action, extra, callback) {
		Q.req('Games/play', ['result'], function (err, res) {
			var msg = Q.firstErrorMessage(err, res && res.errors);
			callback(msg || null, !msg && res && res.slots ? res.slots.result : null);
		}, {method: 'POST', fields: Q.extend({
			publisherId: round.publisherId,
			hostStreamName: round.hostStreamName,
			roundStreamName: round.streamName,
			action: action
		}, extra || {})});
	}
};

/**
 * Define a tool that plays one activity round: its entry form while entries
 * are open, its voting list while voting is, its results once it is over.
 *
 * The activity says only what is particular to it — the form, how to read the
 * form, how one entry looks, and how a vote is cast — and this draws the rest,
 * which is the same for every game: waiting, groups, "your entry is in", the
 * count, ranks and the winner. A Games/round tool creates the tool with
 * managed set and hands it the round by update(); on its own the tool reads
 * the round itself and keeps reading it.
 *
 * @method activity
 * @static
 * @param {String} toolName for example Games/caption
 * @param {Object} spec
 * @param {String} spec.name the word in the CSS classes, for example caption
 * @param {Function} spec.form (round, tool) -> html of the entry fields, without a button
 * @param {Function} spec.read (tool, $form) -> the content to submit; throws a string to refuse
 * @param {Function} spec.entry (entry, round, tool) -> html of one entry's content
 * @param {Function} [spec.fill] (tool, $form, mine) put the person's own entry back in the form
 * @param {Function} [spec.vote] (entry, round) -> html of the vote controls; each control is an element with data-value
 * @param {Function} [spec.body] (round, tool) -> html that replaces the whole body, for a game that has no entries to list
 * @param {Function} [spec.afterDraw] (tool, $el) wire anything the html needs
 */
Games.activity = function (toolName, spec) {
	var esc = Games.esc;

	Q.Tool.define(toolName, function (options) {
		var tool = this;
		tool.data = tool.state.data || null;
		if (tool.data) {
			tool.draw();
		}
		if (tool.state.managed) {
			return;
		}
		tool.refresh();
		tool.watch();
	},

	{
		publisherId: null,
		roundStreamName: null,
		managed: false,
		data: null,
		pollMs: 4000,
		onDraw: new Q.Event()
	},

	{
		refresh: function (callback) {
			var tool = this;
			var state = tool.state;
			Games.Round.load(state.publisherId, state.roundStreamName, function (err, round) {
				if (err) {
					tool.showError(err);
					return callback && callback(err);
				}
				tool.update(round);
				callback && callback(null, round);
			});
		},

		update: function (round) {
			var tool = this;
			var phase = tool.data && tool.data.phase;
			var typing = phase === 'submitting' && round.phase === 'submitting'
				&& !round.mine && $(tool.element).find('.Games_activity_form').length
				&& $(tool.element).find('.Games_activity_form :focus').length;
			tool.data = round;
			if (typing) {
				// a poll must not rebuild the form under somebody's thumbs
				tool.$('.Games_activity_count').text(tool.countText(round));
				return;
			}
			tool.draw();
		},

		/**
		 * Read the round on a timer, and on any message the socket delivers.
		 * The timer is the floor: a phone that lost its socket in a loud room
		 * still catches up within a few seconds.
		 */
		watch: function () {
			var tool = this;
			var state = tool.state;
			var timer = setInterval(function () {
				if (!document.body.contains(tool.element)) {
					return clearInterval(timer);
				}
				if (document.hidden || (tool.data && tool.data.phase === 'over')) {
					return;
				}
				tool.refresh();
			}, state.pollMs);
			tool.Q.beforeRemove.set(function () { clearInterval(timer); }, 'Games_activity');
			Q.Streams.retainWith(tool).get(state.publisherId, state.roundStreamName, function (err) {
				if (err || !this.onMessage) { return; }
				var stream = this;
				['Games/round/phase', 'Games/round/submitted', 'Games/round/closed'].forEach(function (type) {
					stream.onMessage(type).set(function () { tool.refresh(); }, tool);
				});
			});
		},

		/**
		 * Something this person did changed the round. A Games/round tool
		 * around this one hears it and redraws everything; alone, redraw here.
		 */
		changed: function () {
			var tool = this;
			$(tool.element).trigger('Games_changed');
			if (!tool.state.managed) {
				tool.refresh();
			}
		},

		countText: function (round) {
			var n = round.submitted;
			var text = this.text || {};
			return n + ' ' + (n === 1
				? Q.getObject('activity.CountOne', text) || 'entry in'
				: Q.getObject('activity.CountMany', text) || 'entries in');
		},

		showError: function (message) {
			var $e = this.$('.Games_activity_error');
			if (!$e.length) {
				$e = $('<div class="Games_activity_error" role="alert"></div>').prependTo(this.element);
			}
			$e.text(message || '').toggle(!!message);
		},

		draw: function () {
			var tool = this;
			var round = tool.data;
			var t = Q.getObject('activity', tool.text || {}) || {};
			var phase = round.phase;
			var html = '';
			var prompt = round.prompt && round.prompt.text;
			if (prompt && !spec.body) {
				html += '<div class="Games_activity_prompt">' + esc(prompt) + '</div>';
			}
			html += '<div class="Games_activity_error" role="alert" style="display:none"></div>';

			if (spec.body) {
				html += spec.body(round, tool);
			} else if (phase === 'waiting') {
				html += '<div class="Games_activity_note Games_activity_waiting">' + esc(t.Waiting || 'Waiting for the organizer to open entries.') + '</div>';
			} else if (phase === 'grouping') {
				html += tool.groupHtml(round, t);
			} else if (phase === 'submitting') {
				html += tool.submittingHtml(round, t);
			} else if (phase === 'voting') {
				html += '<div class="Games_activity_note">' + esc(t.VoteNote || 'Vote for the one you like best.') + '</div>';
				html += tool.entriesHtml(round, t);
			} else {
				html += tool.entriesHtml(round, t);
			}
			$(tool.element).addClass('Games_activity Games_activity_' + spec.name)
				.attr('data-phase', phase);
			tool.element.innerHTML = html;
			tool.wire();
			spec.afterDraw && spec.afterDraw(tool, $(tool.element));
			Q.handle(tool.state.onDraw, tool, [round]);
		},

		groupHtml: function (round, t) {
			if (round.entrant !== 'group') {
				return '<div class="Games_activity_note">' + esc(t.GroupingUser || 'Get ready.') + '</div>';
			}
			if (!round.group) {
				return '<div class="Games_activity_note Games_activity_nogroup">' + esc(t.NoGroup || 'You are not in a group for this round.') + '</div>';
			}
			return '<div class="Games_activity_group">' +
				'<div class="Games_activity_groupTitle">' + esc(t.YourGroup || 'Your group') + '</div>' +
				'<div class="Games_activity_members">' + round.group.members.map(function (n) {
					return '<span class="Games_activity_member">' + esc(n) + '</span>';
				}).join('') + '</div></div>';
		},

		submittingHtml: function (round, t) {
			var html = '';
			if (!round.loggedIn) {
				return '<div class="Games_activity_note Games_activity_login">' + esc(t.LogIn || 'Log in to take part.') +
					' <button class="Q_button Games_activity_loginButton">' + esc(t.LogInButton || 'Log in') + '</button></div>';
			}
			if (round.entrant === 'group') {
				html += this.groupHtml(round, t);
				if (!round.group) {
					return html;
				}
			}
			var done = !!round.mine;
			if (done) {
				html += '<div class="Games_activity_done">' +
					'<div class="Games_activity_doneNote">' + esc(round.entrant === 'group'
						? (t.GroupEntryIn || 'Your group\'s entry is in.')
						: (t.EntryIn || 'Your entry is in.')) + '</div>' +
					(round.mine.content && !round.mine.hidden && spec.entry
						? '<div class="Games_activity_mine">' + spec.entry(round.mine, round, this) + '</div>' : '') +
					'</div>';
			}
			if (!done || round.allowsResubmit) {
				html += '<form class="Games_activity_form" novalidate>' + spec.form(round, this) +
					'<button type="submit" class="Q_button Games_activity_submit">' +
					esc(done ? (t.Change || 'Change my entry') : (t.Submit || 'Submit')) + '</button></form>';
			}
			html += '<div class="Games_activity_count">' + esc(this.countText(round)) + '</div>';
			return html;
		},

		entriesHtml: function (round, t) {
			var tool = this;
			if (!round.entries.length) {
				return '<div class="Games_activity_note Games_activity_empty">' + esc(t.NoEntries || 'No entries.') + '</div>';
			}
			var over = round.phase === 'over';
			return '<ol class="Games_activity_entries">' + round.entries.map(function (e) {
				var cls = 'Games_activity_entry' + (e.mine ? ' Games_activity_entry_mine' : '') +
					(e.voted != null ? ' Games_activity_entry_voted' : '') +
					(over && e.rank === 1 ? ' Games_activity_entry_winner' : '');
				return '<li class="' + cls + '" data-id="' + esc(e.submissionId) + '" data-rank="' + e.rank + '">' +
					'<div class="Games_activity_entryHead">' +
						(over ? '<span class="Games_activity_rank">' + e.rank + '</span>' : '') +
						'<span class="Games_activity_name">' + esc(e.displayName) + '</span>' +
						(e.mine ? '<span class="Games_activity_badge">' + esc(t.Yours || 'yours') + '</span>' : '') +
						(over || e.voteCount != null ? '<span class="Games_activity_votes">' + (e.voteCount || 0) + ' ♥</span>' : '') +
					'</div>' +
					'<div class="Games_activity_entryBody">' + (spec.entry ? spec.entry(e, round, tool) : '') + '</div>' +
					(e.canVote ? '<div class="Games_activity_voteRow">' + (spec.vote
						? spec.vote(e, round, tool)
						: '<button type="button" class="Q_button Games_activity_vote' + (e.voted != null ? ' Games_activity_vote_on' : '') + '" data-value="1">♥ ' + esc(e.voted != null ? (t.Voted || 'Voted') : (t.Vote || 'Vote')) + '</button>') + '</div>' : '') +
					'</li>';
			}).join('') + '</ol>';
		},

		wire: function () {
			var tool = this;
			var $el = $(tool.element);
			$el.find('.Games_activity_loginButton').on('click', function () {
				Q.Users.login({onSuccess: function () { tool.refresh(); }});
			});
			var $form = $el.find('.Games_activity_form');
			if (spec.fill && tool.data.mine && tool.data.mine.content) {
				spec.fill(tool, $form, tool.data.mine);
			}
			$form.on('submit', function (e) {
				e.preventDefault();
				var content;
				try {
					content = spec.read(tool, $form);
				} catch (message) {
					return tool.showError(typeof message === 'string' ? message : message.message);
				}
				var $b = $form.find('.Games_activity_submit').prop('disabled', true);
				Games.Round.submit(tool.data, content, function (err) {
					$b.prop('disabled', false);
					if (err) {
						return tool.showError(err);
					}
					tool.changed();
				});
			});
			$el.off('.Games_activity').on('click.Games_activity', '.Games_activity_entry [data-value]', function () {
				var $b = $(this);
				var id = $b.closest('.Games_activity_entry').attr('data-id');
				$b.prop('disabled', true);
				Games.Round.vote(tool.data, id, $b.attr('data-value'), function (err) {
					$b.prop('disabled', false);
					if (err) {
						return tool.showError(err);
					}
					tool.changed();
				});
			});
		}
	});
};

})(Q, window.jQuery);
