(function (Q, $) {

var esc = Q.Games.esc;

/**
 * Two truths and a lie. You write three statements and mark the lie. Everyone
 * else taps the statement they think is the lie, and your score is how many of
 * them were fooled. The lie is not sent to anyone until the round is over.
 *
 * @class Games twoTruths
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId
 * @param {String} options.roundStreamName
 */
Q.Games.activity("Games/twoTruths", {
	name: 'twoTruths',

	form: function (round, tool) {
		var t = Q.getObject('activity', tool.text) || {};
		var html = '<div class="Games_twoTruths_fields">';
		for (var i = 0; i < 3; ++i) {
			html += '<label class="Games_twoTruths_field">' +
				'<input type="text" class="Games_twoTruths_statement" name="s' + i + '" maxlength="200" placeholder="' + esc((t.Statement || 'Statement') + ' ' + (i + 1)) + '">' +
				'<span class="Games_twoTruths_lieLabel"><input type="radio" name="lie" value="' + i + '"' + (i === 2 ? ' checked' : '') + '> ' + esc(t.TheLie || 'the lie') + '</span>' +
				'</label>';
		}
		return html + '</div>';
	},

	read: function (tool, $form) {
		var statements = $form.find('.Games_twoTruths_statement').map(function () {
			return $.trim($(this).val());
		}).get();
		if (statements.some(function (s) { return !s; })) {
			throw Q.getObject('activity.AllThree', tool.text) || 'None of the three can be blank.';
		}
		return {statements: statements, lie: parseInt($form.find('input[name=lie]:checked').val(), 10)};
	},

	fill: function (tool, $form, mine) {
		var c = mine.content || {};
		(c.statements || []).forEach(function (s, i) {
			$form.find('input[name=s' + i + ']').val(s);
		});
	},

	// Statements as a list. While voting each one is a button that casts the
	// vote for that position; once the round is over the lie is marked.
	entry: function (entry, round, tool) {
		var c = entry.content || {};
		var t = Q.getObject('activity', tool.text) || {};
		var over = round.phase === 'over';
		var voting = round.phase === 'voting' && entry.canVote;
		return '<ol class="Games_twoTruths_statements">' + (c.statements || []).map(function (s, i) {
			var isLie = over && c.lie === i;
			var picked = entry.voted != null && parseInt(entry.voted, 10) === i;
			var cls = 'Games_twoTruths_item' + (isLie ? ' Games_twoTruths_lie' : '') + (picked ? ' Games_twoTruths_picked' : '');
			return '<li class="' + cls + '" data-index="' + i + '">' +
				(voting
					? '<button type="button" class="Q_button Games_twoTruths_pick' + (picked ? ' Games_activity_vote_on' : '') + '" data-value="' + i + '">' + esc(s) + '</button>'
					: '<span class="Games_twoTruths_text">' + esc(s) + '</span>') +
				(isLie ? '<span class="Games_twoTruths_lieTag">' + esc(t.TheLie || 'the lie') + '</span>' : '') +
				(picked && !voting ? '<span class="Games_twoTruths_yours">' + esc(t.YourPick || 'your pick') + '</span>' : '') +
				'</li>';
		}).join('') + '</ol>';
	},

	// the statements carry the vote controls themselves
	vote: function (entry, round, tool) {
		var t = Q.getObject('activity', tool.text) || {};
		return '<div class="Games_twoTruths_hint">' + esc(entry.voted != null ? (t.Change2 || 'You can change your pick.') : (t.Pick || 'Tap the one you think is the lie.')) + '</div>';
	}
});

})(Q, window.jQuery);
