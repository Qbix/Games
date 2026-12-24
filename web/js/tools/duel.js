(function (Q, $) {

/**
 * Icebreaker duel. Everyone answers the same question in a few words; the
 * answers come up together and people vote for the one they would talk to.
 *
 * @class Games duel
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId
 * @param {String} options.roundStreamName
 */
Q.Games.activity("Games/duel", {
	name: 'duel',

	form: function () {
		return '<label class="Games_duel_label">' +
			'<textarea class="Games_duel_text" name="text" rows="4" maxlength="500"></textarea>' +
			'<span class="Games_duel_counter">0 / 500</span></label>';
	},

	read: function (tool, $form) {
		var text = $.trim($form.find('.Games_duel_text').val());
		if (!text) {
			throw Q.getObject('activity.AnswerFirst', tool.text) || 'Answer the question first.';
		}
		return {text: text};
	},

	fill: function (tool, $form, mine) {
		$form.find('.Games_duel_text').val(mine.content.text || '').trigger('input');
	},

	entry: function (entry) {
		return '<p class="Games_duel_answer">' + Q.Games.esc(entry.content && entry.content.text) + '</p>';
	},

	afterDraw: function (tool, $el) {
		$el.find('.Games_duel_text').on('input', function () {
			$el.find('.Games_duel_counter').text(this.value.length + ' / 500');
		});
	}
});

})(Q, window.jQuery);
