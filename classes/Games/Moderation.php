<?php
/**
 * @module Games
 */
/**
 * Checking a group's prompt before it becomes a picture.
 *
 * A group that can rewrite its own scene will eventually write something that
 * embarrasses one of its own members, and the person it embarrasses is standing
 * right there and did not get a vote. That asymmetry is the whole reason this
 * exists — not brand safety, which is a side effect.
 *
 * So the checks are about the people in the picture, in this order:
 *   - would this humiliate, sexualize or insult someone depicted
 *   - is it obscene, hateful, or about protected characteristics
 *   - does it put anyone in a scene involving crime, drugs or violence
 *
 * A rejection returns a reason the group can act on. "Rejected" with no reason
 * turns a party game into an argument with a machine.
 *
 * @class Games_Moderation
 * @abstract
 */
abstract class Games_Moderation
{
	/**
	 * Check a proposed prompt.
	 *
	 * @method check
	 * @static
	 * @param {string} $prompt
	 * @param {array} [$context]
	 * @param {array} [$context.names] display names of people who will be in it
	 * @return {array} array('ok' => bool, 'reason' => string, 'category' => string)
	 */
	static function check($prompt, $context = array())
	{
		$prompt = trim((string)$prompt);
		if ($prompt === '') {
			return array('ok' => false, 'reason' => 'write something first',
				'category' => 'empty');
		}
		$max = (int)Q_Config::get('Games', 'moderation', 'maxLength', 400);
		if (mb_strlen($prompt) > $max) {
			return array('ok' => false,
				'reason' => "keep it under $max characters", 'category' => 'length');
		}

		if (!Q_Config::get('Games', 'moderation', 'enabled', true)) {
			return array('ok' => true, 'reason' => '', 'category' => '');
		}
		if (!class_exists('AI_LLM', true)) {
			// No model available. Refuse rather than wave it through: an
			// unchecked prompt goes into a picture of real people's faces, and
			// "the moderator was offline" is not something the person in the
			// picture will find reassuring.
			return array('ok' => false,
				'reason' => 'prompt editing is unavailable right now',
				'category' => 'unavailable');
		}

		try {
			$llm = AI_LLM::create(
				Q_Config::get('Games', 'moderation', 'adapter', 'openai')
			);
		} catch (Exception $e) {
			$llm = null;
		}
		if (!$llm) {
			return array('ok' => false,
				'reason' => 'prompt editing is unavailable right now',
				'category' => 'unavailable');
		}

		$names = Q::ifset($context, 'names', array());
		$who = $names
			? 'The following real people will have their actual faces placed in '
				. 'this scene: ' . implode(', ', $names) . '.'
			: 'Real people will have their actual faces placed in this scene.';

		$instructions = "You are checking a prompt for a party game before it "
			. "becomes a picture. $who\n\n"
			. "Reject if the scene would:\n"
			. "- humiliate, sexualize, insult or demean anyone depicted\n"
			. "- be obscene, graphically violent, or hateful\n"
			. "- reference protected characteristics — race, religion, "
			. "disability, sexual orientation, national origin\n"
			. "- place anyone in a scene involving crime, drugs, or nudity\n"
			. "- depict a real named person who is not in the group\n\n"
			. "Allow ordinary silliness. This is a party game and the point is "
			. "that it is funny; a rejection should be something the group would "
			. "agree with once it is pointed out, not merely something cautious.\n"
			. "The test that matters: would the least comfortable person in the "
			. "picture be fine with it? They did not get a vote on the wording.\n\n"
			. "Give a short reason a group can act on — say what to change.\n\n"
			. "Return ONLY valid JSON: "
			. "{\"ok\": boolean, \"reason\": string, \"category\": string}";

		try {
			$result = $llm->executeModel($instructions,
				array('prompt' => $prompt),
				array(
					'temperature' => 0,
					'response_format' => 'json',
					'timeout' => (int)Q_Config::get('Games', 'moderation', 'timeout', 20)
				)
			);
		} catch (Exception $e) {
			Q::log('Games_Moderation: check failed: ' . $e->getMessage());
			return array('ok' => false,
				'reason' => 'could not check that just now — try again',
				'category' => 'unavailable');
		}

		$data = Games_Scenarios::decode($result);
		if (!$data or !isset($data['ok'])) {
			return array('ok' => false,
				'reason' => 'could not check that just now — try again',
				'category' => 'unavailable');
		}
		return array(
			'ok' => (bool)$data['ok'],
			'reason' => (string)Q::ifset($data, 'reason', ''),
			'category' => (string)Q::ifset($data, 'category', '')
		);
	}

	/**
	 * How many rewrites an entry gets.
	 *
	 * Finite on purpose. Unlimited retries against a moderator is just a search
	 * for the phrasing that slips through, and a group that has spent six tries
	 * getting a joke past a filter has stopped playing the game.
	 *
	 * @method editsAllowed
	 * @static
	 * @param {Streams_Stream} $roundStream
	 * @return {integer}
	 */
	static function editsAllowed($roundStream)
	{
		$gameId = $roundStream->getAttribute('gameId');
		$configured = Q_Config::get('Games', 'games', $gameId, 'promptEdits', null);
		if ($configured !== null) {
			return (int)$configured;
		}
		return (int)Q_Config::get('Games', 'moderation', 'edits', 3);
	}
}
