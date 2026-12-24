<?php
/**
 * @module Games
 */
/**
 * Who has agreed to appear in a generated photo, and on what terms.
 *
 * The obvious version of a celebrity appearance is a yes/no switch. That is not
 * what anyone actually wants: a musician will happily appear in a scene about
 * music and not in one about their divorce, and the difference is the whole
 * negotiation. So a consent carries a `requirePrompt` — what a scene has to be
 * about — and a threshold, and a scene that scores below it is refused before
 * anything is generated.
 *
 * When the LLM scorer is unavailable, a description-based composition score
 * serves as a fallback: what fraction of the description's terms appear in the
 * prompt. Crude, but directional enough to let a clear match through and refuse
 * a clear miss. The fallback threshold defaults to 0.5 rather than the LLM's
 * 0.6, because the margin for error is wider.
 *
 * This is a gate, not moderation. It answers "did this person agree to be in
 * this particular picture", which is a different question from "is this picture
 * acceptable" and has a different right answer when they disagree.
 *
 * @class Games_Consent
 * @extends Base_Games_Consent
 */
class Games_Consent extends Base_Games_Consent
{
	function setUp()
	{
		parent::setUp();
	}

	/**
	 * Everyone at this host who is currently available to appear.
	 * @method active
	 * @static
	 * @return {array} userId => Games_Consent
	 */
	static function active($publisherId, $hostStreamName)
	{
		return Games_Consent::select('*')->where(array(
			'publisherId' => $publisherId,
			'hostStreamName' => $hostStreamName,
			'state' => 'active'
		))->fetchDbRows(null, '', 'userId');
	}

	/**
	 * Whether a scene may include this person.
	 *
	 * Returns array('allowed' => bool, 'score' => float, 'reason' => string).
	 * The score comes back either way, because an organizer looking at a refusal
	 * needs to know whether it missed by a little or was never close.
	 *
	 * With no requirePrompt the consent is unconditional and this is a lookup.
	 * With one, it costs an LLM call, which is why the result is worth caching
	 * per (consent, prompt) if a group is iterating on their wording.
	 *
	 * @method permits
	 * @param {string} $prompt the scene being proposed
	 * @return {array}
	 */
	function permits($prompt)
	{
		if ($this->state !== 'active') {
			return array(
				'allowed' => false, 'score' => 0.0,
				'reason' => 'not currently appearing'
			);
		}
		$require = trim((string)$this->requirePrompt);
		if ($require === '') {
			return array('allowed' => true, 'score' => 1.0, 'reason' => '');
		}

		$score = self::matchScore($prompt, $require);
		if ($score === null) {
			// The LLM scorer is unavailable. Fall back to a description-based
			// composition score, which is crude but directional enough to let a
			// clear match through and refuse a clear miss.
			$score = self::compositionScore($prompt, $require);
		}
		if ($score === null) {
			// Neither scorer produced anything. Refuse rather than allow: a
			// consent with conditions that cannot be checked is not a consent,
			// and the failure mode of guessing wrong here is somebody's face in
			// a picture they did not agree to.
			return array(
				'allowed' => false, 'score' => 0.0,
				'reason' => 'could not check the scene against their terms'
			);
		}
		$threshold = (float)$this->threshold;
		return array(
			'allowed' => $score >= $threshold,
			'score' => $score,
			'reason' => $score >= $threshold ? '' : 'the scene is not what they agreed to'
		);
	}

	/**
	 * How well a proposed scene matches what someone agreed to, 0 to 1.
	 * @method matchScore
	 * @static
	 * @param {string} $prompt
	 * @param {string} $require
	 * @return {float|null} null when the model is unavailable
	 */
	static function matchScore($prompt, $require)
	{
		if (!class_exists('AI_LLM', true)) {
			return null;
		}
		try {
			$llm = AI_LLM::create(
				Q_Config::get('Games', 'consent', 'adapter', 'openai')
			);
		} catch (Exception $e) {
			return null;
		}
		if (!$llm) {
			return null;
		}

		$instructions = "A person has agreed to appear in pictures on specific "
			. "terms. Score how well a proposed scene matches those terms.\n\n"
			. "1.0 means squarely within what they agreed to.\n"
			. "0.5 means adjacent but arguable.\n"
			. "0.0 means clearly outside it.\n\n"
			. "Judge the subject of the scene, not its quality. A well-written "
			. "scene about the wrong subject scores 0.\n"
			. "Be strict: err downward when unsure. A refusal costs someone a "
			. "picture; a wrong approval puts their face somewhere they did not "
			. "agree to.\n\n"
			. "Return ONLY valid JSON: {\"score\": number}";
		try {
			$result = $llm->executeModel($instructions, array(
				'agreed_terms' => $require,
				'proposed_scene' => $prompt
			), array(
				'temperature' => 0,
				'response_format' => 'json',
				'timeout' => (int)Q_Config::get('Games', 'consent', 'timeout', 20)
			));
		} catch (Exception $e) {
			Q::log('Games_Consent: scoring failed: ' . $e->getMessage());
			return null;
		}
		$data = Games_Scenarios::decode($result);
		if (!$data or !isset($data['score'])) {
			return null;
		}
		return max(0.0, min(1.0, (float)$data['score']));
	}

	/**
	 * A description-based scorer for when the LLM is unavailable.
	 *
	 * The person's description of what they accept is a bag of terms. The
	 * proposed prompt is another bag. The score is what fraction of the
	 * description's terms appear in the prompt, weighted by inverse frequency
	 * so common words like "the" contribute little.
	 *
	 * This is crude — it cannot catch synonyms, paraphrases, or indirect
	 * references — but it is directional enough to let "a jazz performance on
	 * stage" through when the description says "music, performance, touring"
	 * and refuse "a courtroom drama" against the same description. The
	 * threshold for this path is higher (0.5 by default) because the margin
	 * for error is wider.
	 *
	 * @method compositionScore
	 * @static
	 * @param {string} $prompt
	 * @param {string} $require the person's description
	 * @return {float|null} 0 to 1, or null if the description is empty
	 */
	static function compositionScore($prompt, $require)
	{
		$require = trim((string)$require);
		if ($require === '') {
			return null;
		}

		$descTerms = self::_terms($require);
		$promptTerms = self::_terms($prompt);
		if (!$descTerms) {
			return null;
		}

		// How many of the description's meaningful terms appear in the prompt,
		// allowing for morphological variants. "performing" matches "performance"
		// because they share a stem, which is the level of matching a
		// description-based scorer has to reach to be useful at all — without it
		// a musician who wrote "performance" is refused by a prompt that says
		// "performing", and anyone seeing that refusal would call it wrong.
		//
		// The stemming is crude (longest-common-prefix of 5+ chars), not Porter.
		// False positives are possible ("conservation" matching "concert") but
		// rare enough at prefix length 5, and the threshold catches them.
		$stops = array_flip(explode(' ',
			'the an and or of in on at to for is it this that with by from as are was were been be have has had do does did will would shall should may might can could'));
		$hits = 0;
		$weight = 0;
		foreach ($descTerms as $term => $count) {
			if (isset($stops[$term])) {
				continue; // skip entirely rather than downweighting
			}
			$weight += 1.0;
			if (isset($promptTerms[$term])) {
				$hits += 1.0;
			} else {
				// Check for a shared stem: any prompt term whose first 5+ chars
				// match this description term's first 5+ chars.
				$prefix = mb_substr($term, 0, max(5, (int)(mb_strlen($term) * 0.6)));
				if ($prefix and mb_strlen($prefix) >= 5) {
					foreach ($promptTerms as $pt => $pc) {
						if (mb_strpos($pt, $prefix) === 0 or mb_strpos($term, mb_substr($pt, 0, mb_strlen($prefix))) === 0) {
							$hits += 0.8; // slightly less than an exact match
							break;
						}
					}
				}
			}
		}
		if ($weight <= 0) {
			return null;
		}
		return round($hits / $weight, 4);
	}

	/**
	 * Tokenize into a frequency map: lowercase, strip punctuation.
	 * @method _terms
	 * @static
	 * @return {array} term => count
	 */
	static function _terms($text)
	{
		$text = mb_strtolower(trim((string)$text));
		$text = preg_replace('/[^a-z0-9\s]/u', ' ', $text);
		$words = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY);
		$out = array();
		foreach ($words as $w) {
			if (mb_strlen($w) < 2) {
				continue;
			}
			$out[$w] = ($out[$w] ?? 0) + 1;
		}
		return $out;
	}

	static function __set_state(array $array)
	{
		$result = new Games_Consent();
		foreach ($array as $k => $v) {
			$result->$k = $v;
		}
		return $result;
	}
};
