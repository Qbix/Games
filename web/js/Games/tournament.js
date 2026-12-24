/**
 * Client-side for the tournament page: enter, withdraw, and start for its
 * director. The bracket under the buttons is the Games/bracket tool.
 */
(function (Q, $) {

Q.page('Games/tournament', function () {
	var data = Q.getObject('Games.tournament', Q);
	if (!data) { return function () {}; }

	function act(action, $button) {
		if (!Q.Users.loggedInUserId()) {
			return Q.Users.login({onSuccess: function () { act(action, $button); }});
		}
		$button.prop('disabled', true);
		Q.req('Games/tournament', ['result'], function (err, res) {
			$button.prop('disabled', false);
			var msg = Q.firstErrorMessage(err, res && res.errors);
			if (msg) {
				return Q.alert(msg);
			}
			if (action === 'start') {
				return location.reload();
			}
			var entering = action === 'enter';
			$('.Games_tournamentPage_enter').toggle(!entering);
			$('.Games_tournamentPage_withdraw').toggle(entering);
			var n = Q.getObject('slots.result.count', res);
			if (n != null) {
				$('.Games_tournamentPage_count').text(n + (data.entrantsMax ? ' / ' + data.entrantsMax : '') + ' entered');
			}
		}, {method: 'POST', fields: {
			action: action,
			publisherId: data.publisherId,
			streamName: data.streamName
		}});
	}

	$('.Games_tournamentPage_enter').on('click', function () { act('enter', $(this)); });
	$('.Games_tournamentPage_withdraw').on('click', function () { act('withdraw', $(this)); });
	$('.Games_tournamentPage_start').on('click', function () { act('start', $(this)); });

	return function () {
		$('.Games_tournamentPage button').off('click');
	};
});

})(Q, window.jQuery);
