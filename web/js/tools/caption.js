(function (Q, $) {

/**
 * Caption battle. Each group writes one caption for the prompt, then everyone
 * else votes for the one they like best.
 *
 * @class Games caption
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId
 * @param {String} options.roundStreamName
 */
Q.Games.activity("Games/caption", {
	name: 'caption',

	form: function (round) {
		var max = (round.prompt && round.prompt.maxLength) || 140;
		return '<label class="Games_caption_label">' +
			'<textarea class="Games_caption_text" name="text" rows="3" maxlength="' + max + '"></textarea>' +
			'<span class="Games_caption_counter" data-max="' + max + '">0 / ' + max + '</span></label>';
	},

	read: function (tool, $form) {
		var text = $.trim($form.find('.Games_caption_text').val());
		if (!text) {
			throw Q.getObject('activity.WriteFirst', tool.text) || 'Write something first.';
		}
		return {text: text};
	},

	fill: function (tool, $form, mine) {
		$form.find('.Games_caption_text').val(mine.content.text || '').trigger('input');
	},

	entry: function (entry) {
		return '<p class="Games_caption_caption">' + Q.Games.esc(entry.content && entry.content.text) + '</p>';
	},

	afterDraw: function (tool, $el) {
		$el.find('.Games_caption_text').on('input', function () {
			var $c = $el.find('.Games_caption_counter');
			$c.text(this.value.length + ' / ' + $c.attr('data-max'));
		});
	}
});

})(Q, window.jQuery);
