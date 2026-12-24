/**
 * Client-side for the consent page: allow, pause or withdraw, and what kind of
 * scene a person may appear in.
 */
(function (Q, $) {

Q.page('Games/consent', function () {
	var data = Q.getObject('Games.consent', Q);
	if (!data) { return function () {}; }

	function send(action, $button) {
		if (!Q.Users.loggedInUserId()) {
			return Q.Users.login({onSuccess: function () { send(action, $button); }});
		}
		var fields = {
			publisherId: data.publisherId,
			hostStreamName: data.hostStreamName,
			action: action
		};
		if (action === 'offer') {
			fields.requirePrompt = $.trim($('.Games_consentPage_prompt').val());
		}
		$('.Games_consentPage_error').remove();
		$button.prop('disabled', true);
		Q.req('Games/consent', ['consent'], function (err, res) {
			$button.prop('disabled', false);
			var msg = Q.firstErrorMessage(err, res && res.errors);
			if (msg) {
				return $('<div class="Games_consentPage_error" role="alert"></div>').text(msg)
					.insertBefore('.Games_consentPage_actions');
			}
			var state = res.slots.consent.state;
			$('.Games_consentPage').attr('data-state', state);
			$('.Games_consentPage_state').text(state);
		}, {method: 'POST', fields: fields});
	}

	$('.Games_consentPage_allow').on('click', function () { send('offer', $(this)); });
	$('.Games_consentPage_pause').on('click', function () { send('pause', $(this)); });
	$('.Games_consentPage_withdraw').on('click', function () { send('withdraw', $(this)); });

	return function () {
		$('.Games_consentPage button').off('click');
	};
});

})(Q, window.jQuery);
