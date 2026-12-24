(function (Q, $) {

var esc = Q.Games.esc;

/**
 * The open tables of one table game. Start a new one, or join one that is
 * waiting for players. Joining takes you to the table's page, where the
 * game's own board tool draws the game.
 *
 * @class Games lobby
 * @constructor
 * @param {Object} options
 * @param {String} options.gameId
 * @param {String} [options.publisherId] the lobby's publisher, the community by default
 */
Q.Tool.define("Games/lobby", function (options) {
	var tool = this;
	if (!tool.state.gameId) {
		throw new Q.Error("Games/lobby: gameId is required");
	}
	tool.refresh();
	var timer = setInterval(function () {
		if (!document.body.contains(tool.element)) {
			return clearInterval(timer);
		}
		if (!document.hidden) {
			tool.refresh();
		}
	}, tool.state.pollMs);
	tool.Q.beforeRemove.set(function () { clearInterval(timer); }, 'Games_lobby');
},

{
	gameId: null,
	publisherId: null,
	pollMs: 6000,
	onRefresh: new Q.Event()
},

{
	refresh: function () {
		var tool = this;
		var state = tool.state;
		Q.req('Games/lobby', ['tables'], function (err, res) {
			var msg = Q.firstErrorMessage(err, res && res.errors);
			if (msg) {
				return console.warn('Games/lobby: ' + msg);
			}
			tool.draw(res.slots.tables);
			Q.handle(state.onRefresh, tool, [res.slots.tables]);
		}, {fields: {gameId: state.gameId}});
	},

	draw: function (data) {
		var tool = this;
		var t = Q.getObject('lobby', tool.text || {}) || {};
		var html = '<div class="Games_lobby_error" role="alert" style="display:none"></div>';
		if (!data.tables.length) {
			html += '<p class="Games_lobby_empty">' + esc(t.NoTables || 'No open tables. Start one.') + '</p>';
		} else {
			html += '<ul class="Games_lobby_tables">' + data.tables.map(function (table) {
				return '<li class="Games_lobby_table" data-stream-name="' + esc(table.streamName) + '">' +
					'<span class="Games_lobby_tableName">' + esc(table.title) + '</span>' +
					'<span class="Games_lobby_tableMeta">' + esc(table.host) + ' · ' + table.players + ' ' + esc(t.Players || 'players') + '</span>' +
					'<button type="button" class="Q_button Games_lobby_join" data-url="' + esc(table.url) + '" data-publisher="' + esc(table.publisherId) + '" data-name="' + esc(table.streamName) + '">' + esc(t.Join || 'Join') + '</button>' +
					'</li>';
			}).join('') + '</ul>';
		}
		html += '<button type="button" class="Q_button Games_lobby_create">' + esc(t.Create || 'Start a table') + '</button>';
		tool.element.innerHTML = html;
		$(tool.element).addClass('Games_lobby');
		tool.$('.Games_lobby_create').on('click', function () {
			tool.login(function () { tool.create(); });
		});
		tool.$('.Games_lobby_join').on('click', function () {
			var $b = $(this);
			tool.login(function () { tool.join($b.attr('data-publisher'), $b.attr('data-name'), $b.attr('data-url')); });
		});
	},

	login: function (callback) {
		if (Q.Users.loggedInUserId()) {
			return callback();
		}
		Q.Users.login({onSuccess: callback});
	},

	fail: function (message) {
		this.$('.Games_lobby_error').text(message).show();
	},

	create: function () {
		var tool = this;
		Q.req('Games/game', ['stream'], function (err, res) {
			var msg = Q.firstErrorMessage(err, res && res.errors);
			if (msg) {
				return tool.fail(msg);
			}
			var s = res.slots.stream;
			Q.handle(Q.url('Games/game/' + tool.state.gameId + '/' + s.publisherId + '/' + s.name.split('/').pop()));
		}, {method: 'POST', fields: {gameId: tool.state.gameId}});
	},

	join: function (publisherId, streamName, url) {
		var tool = this;
		Q.Streams.Stream.join(publisherId, streamName, function (err) {
			if (err) {
				return tool.fail(Q.firstErrorMessage(err));
			}
			Q.handle(url);
		});
	}
});

})(Q, window.jQuery);
