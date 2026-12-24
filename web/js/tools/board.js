(function ($, window, undefined) {

/**
 * Hosts a game. Owns everything that is the same across games — stream
 * retention, hand synchronization, move posting, the clock, turn state — and
 * delegates rendering to whatever tool the sub-plugin registered.
 *
 * The sub-plugin's tool receives its state through options and gets a reference
 * back to this tool as `state.board`, so it calls `board.move({...})` and never
 * touches Q.req itself. That keeps the concurrency token in one place.
 *
 * @class Games board
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId
 * @param {String} options.streamName
 */
Q.Tool.define("Games/board", function (options) {
	var tool = this;
	var state = tool.state;

	if (!state.publisherId || !state.streamName) {
		throw new Q.Error("Games/board: publisherId and streamName are required");
	}

	tool.hand = { content: {}, version: 0 };
	tool.userId = Q.Users.loggedInUserId();

	Q.Streams.retainWith(tool).get(
		state.publisherId, state.streamName,
		function (err) {
			if (err) { return console.warn(err); }
			tool.stream = this;
			tool.gameId = this.getAttribute('gameId');
			tool._listen();
			tool.refresh();
		}
	);
},

{
	publisherId: null,
	streamName: null,
	onRefresh: new Q.Event(),
	onMove: new Q.Event(),
	onHand: new Q.Event(),
	onEnded: new Q.Event()
},

{
	refresh: function () {
		var tool = this;
		var stream = tool.stream;
		if (!stream) { return; }

		var toolName = Q.getObject(
			['Games', 'config', 'tool'], Q
		) || tool.state.gameTool;
		if (!toolName) {
			return console.warn("Games/board: no tool registered for " + tool.gameId);
		}
		if (toolName === 'Games/board') {
			// A board that draws a board draws itself again, without end.
			return console.warn("Games/board: the tool for " + tool.gameId + " must draw the game, not Games/board itself");
		}

		Q.Tool.clear(tool.element);
		var el = Q.Tool.setUpElement('div', toolName, {
			publisherId: stream.fields.publisherId,
			streamName: stream.fields.name,
			state: stream.getAttribute('state'),
			hand: tool.hand.content,
			turn: stream.getAttribute('turn'),
			teams: stream.getAttribute('teams'),
			board: tool
		}, 'game', tool.prefix);
		tool.element.appendChild(el);
		Q.activate(el, function () {
			tool.game = Q.Tool.from(el, toolName);
			tool.fetchHand();
			tool.state.onRefresh.handle.call(tool);
		});
	},

	/**
	 * Fetch this player's private state.
	 *
	 * Called on load and on every socket reconnect, not only when something
	 * changes. Users_Socket::emitToUser returns false and queues nothing when a
	 * player has no clients online, so anyone who was backgrounded during a deal
	 * finds out about it here or not at all. The version tells us whether we
	 * missed a push while we were away.
	 */
	fetchHand: function (callback) {
		var tool = this;
		var state = tool.state;
		Q.req('Games/playerState', ['playerState'], function (err, res) {
			var msg = Q.firstErrorMessage(err, res && res.errors);
			if (msg) {
				// A spectator has no hand; that's not an error worth surfacing.
				return callback && callback(msg);
			}
			var hand = res.slots.playerState;
			tool._applyHand(hand.content, hand.version);
			if (hand.moveCount !== tool.moveCount()) {
				// We were away long enough to miss moves too.
				Q.Streams.refresh(function () { tool.refresh(); });
			}
			callback && callback(null, hand);
		}, {
			fields: {
				publisherId: state.publisherId,
				streamName: state.streamName
			}
		});
	},

	_applyHand: function (content, version) {
		var tool = this;
		if (version <= tool.hand.version) {
			return false; // an out-of-order push, or a re-fetch of what we have
		}
		tool.hand = { content: content, version: version };
		if (tool.game && tool.game.setHand) {
			tool.game.setHand(content);
		}
		tool.state.onHand.handle.call(tool, content, version);
		return true;
	},

	moveCount: function () {
		return this.stream ? (this.stream.getAttribute('moveCount') || 0) : 0;
	},

	myTurn: function () {
		var tool = this;
		if (!tool.stream) { return false; }
		var turn = tool.stream.getAttribute('turn');
		if (!turn) { return false; }
		if (turn === tool.userId) { return true; }
		var teams = tool.stream.getAttribute('teams') || {};
		return !!(teams[turn] && teams[turn].indexOf(tool.userId) >= 0);
	},

	/**
	 * Submit a move. Sends the moveCount we believe we're moving from; the
	 * server rejects anything stale rather than applying it to a position we
	 * weren't looking at. On rejection we refresh and hand control back — the
	 * game tool decides whether to re-offer the move.
	 */
	move: function (move, callback) {
		var tool = this;
		var state = tool.state;
		if (!tool.myTurn()) {
			return callback && callback("It is not your turn.");
		}
		var moveCount = tool.moveCount();
		Q.req('Games/move', ['result'], function (err, res) {
			var msg = Q.firstErrorMessage(err, res && res.errors);
			if (msg) {
				Q.Streams.refresh(function () { tool.refresh(); });
				return callback && callback(msg);
			}
			callback && callback(null, res.slots.result);
		}, {
			method: 'POST',
			fields: {
				publisherId: state.publisherId,
				streamName: state.streamName,
				move: JSON.stringify(move),
				moveCount: moveCount
			}
		});
	},

	/**
	 * Broadcast something transient — a pointer, a card being dragged, a
	 * thinking indicator. Never stored, so never replayed.
	 */
	ephemeral: function (type, payload) {
		var tool = this;
		if (!tool.stream) { return; }
		tool.stream.ephemeralPush
			? tool.stream.ephemeralPush(type, payload)
			: tool.stream.ephemeral({ type: type, payload: payload });
	},

	_listen: function () {
		var tool = this;
		var stream = tool.stream;

		stream.onMessage('Games/game/moved').set(function (msg) {
			var inst = JSON.parse(msg.instructions || '{}');
			// Apply the diff locally so we match what a refresh would return,
			// per the Streams convention. One message per move, so this is a
			// straight replay.
			if (tool.game && tool.game.applyMove) {
				tool.game.applyMove(inst, msg.byUserId);
			} else {
				tool.refresh();
			}
			tool.state.onMove.handle.call(tool, inst, msg);
		}, tool);

		stream.onMessage('Games/game/started').set(function (msg) {
			tool.fetchHand(function () { tool.refresh(); });
		}, tool);

		stream.onMessage('Games/game/ended').set(function (msg) {
			var inst = JSON.parse(msg.instructions || '{}');
			tool.state.onEnded.handle.call(tool, inst, msg);
		}, tool);

		// The fast path for private state. Best effort by design — see fetchHand.
		Q.Socket.onEvent('Games/playerState').set(function (data) {
			if (data.publisherId !== stream.fields.publisherId
			 || data.streamName !== stream.fields.name) {
				return;
			}
			tool._applyHand(data.content, data.version);
		}, tool);

		// Anything that happened while the socket was down is invisible to us,
		// so re-sync both halves on reconnect rather than assuming continuity.
		Q.Socket.onConnect('Streams', Q.nodeUrl()).set(function () {
			tool.fetchHand(function () {
				Q.Streams.refresh(function () { tool.refresh(); });
			});
		}, tool);
	},

	Q: {
		beforeRemove: function () {
			$(this.element).off('.Games_board');
		}
	}
});

})(window.jQuery, window);
