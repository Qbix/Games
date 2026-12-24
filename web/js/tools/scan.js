(function (Q, $) {

var esc = Q.Games.esc;

/**
 * What somebody sees after pointing a camera at another person's code. It
 * asks before it does anything, because redeeming the code tells the other
 * person's phone, and a link that did that on load would announce meetings
 * that had not happened.
 *
 * @class Games scan
 * @constructor
 * @param {Object} options
 * @param {String} options.token the code from the link
 * @param {String} options.name who the code belongs to
 */
Q.Tool.define("Games/scan", function (options) {
	var tool = this;
	tool.draw();
},

{
	token: null,
	name: '',
	roundStreamName: '',
	onMet: new Q.Event()
},

{
	draw: function () {
		var tool = this;
		var state = tool.state;
		var t = Q.getObject('scan', tool.text || {}) || {};
		$(tool.element).addClass('Games_scan').html(
			'<div class="Games_scan_who">' + esc(state.name) + '</div>' +
			'<p class="Games_scan_ask">' + esc(t.Ask || 'Meet this person? They will see that you scanned them.') + '</p>' +
			'<div class="Games_scan_error" role="alert" style="display:none"></div>' +
			'<button type="button" class="Q_button Games_scan_meet">' + esc(t.Meet || 'Meet') + '</button>'
		);
		tool.$('.Games_scan_meet').on('click', function () {
			if (!Q.Users.loggedInUserId()) {
				return Q.Users.login({onSuccess: function () { tool.redeem(); }});
			}
			tool.redeem();
		});
	},

	redeem: function () {
		var tool = this;
		var state = tool.state;
		var t = Q.getObject('scan', tool.text || {}) || {};
		var $b = tool.$('.Games_scan_meet').prop('disabled', true);
		Q.req('Games/scan', ['result'], function (err, res) {
			$b.prop('disabled', false);
			var msg = Q.firstErrorMessage(err, res && res.errors);
			if (msg) {
				return tool.$('.Games_scan_error').text(msg).show();
			}
			var r = res.slots.result;
			var shared = r.shared || [];
			$(tool.element).attr('data-met', '1').html(
				'<div class="Games_scan_who">' + esc(r.displayName) + '</div>' +
				'<p class="Games_scan_met">' + esc(r.first ? (t.Met || 'You met.') : (t.MetBefore || 'You had met already.')) + '</p>' +
				(shared.length
					? '<div class="Games_scan_sharedTitle">' + esc(t.Shared || 'You both like') + '</div><ul class="Games_scan_shared">' +
						shared.map(function (s) { return '<li class="Games_scan_interest">' + esc(s) + '</li>'; }).join('') + '</ul>'
					: '<p class="Games_scan_nothing">' + esc(t.NothingShared || 'No interests in common yet. Ask them something.') + '</p>')
			);
			Q.handle(state.onMet, tool, [r]);
		}, {method: 'POST', fields: {token: state.token, roundStreamName: state.roundStreamName || ''}});
	}
});

})(Q, window.jQuery);
