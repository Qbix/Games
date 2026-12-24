<?php
/**
 * @module Games
 */
/**
 * Fantasy scenarios written from what a group has in common.
 *
 * The scan already tells us two things at once: that these people met, and what
 * they share. `Streams/interests` surfaces the second on a profile; this turns it
 * into the scene they end up in. Two people who both picked scuba diving and
 * jazz get a scene about scuba diving and jazz, which is a better joke than a
 * generic throne room and is the reason to scan a third person rather than stop
 * at two.
 *
 * Cached by the interest set, not by the people. The same pair of interests
 * produces the same scene at every event forever, which means the LLM is called
 * once per distinct combination across the whole platform rather than once per
 * group. Combinations recur far more than groups do.
 *
 * @class Games_Scenarios
 * @abstract
 */
abstract class Games_Scenarios
{
	/**
	 * Stable key for a set of interests.
	 *
	 * Sorted and normalized first, so {jazz, scuba} and {scuba, Jazz} are one
	 * cache entry rather than two. Group size is folded in because a scene for
	 * two is not a scene for six — a duet and a heist crew want different rooms.
	 *
	 * @method key
	 * @static
	 * @param {array} $interests
	 * @param {integer} $entrantCount
	 * @return {array} array($hash, $sortedInterests)
	 */
	static function key(array $interests, $entrantCount)
	{
		$normalized = array();
		foreach ($interests as $interest) {
			$n = Q_Utils::normalize(trim((string)$interest));
			if ($n !== '') {
				$normalized[$n] = $n;
			}
		}
		$normalized = array_values($normalized);
		sort($normalized);
		// Cap the count: past a certain size the scene stops depending on the
		// exact number, and every size beyond that would be its own cache miss.
		$bucket = min((int)$entrantCount, 6);
		$hash = hash('sha256', $bucket . '|' . implode(',', $normalized));
		return array($hash, $normalized);
	}

	/**
	 * A scenario for these people, written once and reused after.
	 *
	 * @method forInterests
	 * @static
	 * @param {array} $interests shared interest titles
	 * @param {integer} $entrantCount
	 * @param {array} [$options]
	 * @param {boolean} [$options.generate=true] set false to look up only
	 * @return {Games_Scenario|null}
	 */
	static function forInterests(array $interests, $entrantCount, $options = array())
	{
		list($hash, $normalized) = self::key($interests, $entrantCount);

		$row = new Games_Scenario();
		$row->hash = $hash;
		if ($row->retrieve()) {
			if ($row->state === 'rejected') {
				return null;
			}
			$row->usageCount = (int)$row->usageCount + 1;
			$row->save();
			return $row;
		}
		if (!Q::ifset($options, 'generate', true)) {
			return null;
		}

		$written = self::generate($normalized, $entrantCount);
		if (!$written) {
			return null;
		}

		$row->interests = Q::json_encode($normalized);
		$row->title = Q::ifset($written, 'title', 'A scene');
		$row->prompt = Q::ifset($written, 'prompt', '');
		$row->entrantCount = min((int)$entrantCount, 6);
		$row->gameId = Q::ifset($options, 'gameId', '');
		$row->state = 'generated';
		$row->usageCount = 1;
		$row->save(true);
		return $row;
	}

	/**
	 * Ask the LLM for a scene. Returns title and prompt, or null.
	 *
	 * The instructions carry most of the design. A scenario has to place a known
	 * number of people, has to be flattering rather than merely funny — people
	 * are going to see themselves in it in front of colleagues — and has to be
	 * about the interests rather than merely mention them, which is the
	 * difference between "jazz musicians on a submarine" and "a submarine, with
	 * jazz playing".
	 *
	 * @method generate
	 * @static
	 * @param {array} $interests normalized
	 * @param {integer} $entrantCount
	 * @return {array|null}
	 */
	static function generate(array $interests, $entrantCount)
	{
		if (!class_exists('AI_LLM', true) or !$interests) {
			return null;
		}
		$adapter = Q_Config::get('Games', 'scenarios', 'adapter', 'openai');
		try {
			$llm = AI_LLM::create($adapter);
		} catch (Exception $e) {
			return null;
		}
		if (!$llm) {
			return null;
		}

		$list = implode(', ', $interests);
		$instructions = "You write short scene descriptions for a party game "
			. "where a group's faces are composited into a fantasy picture.\n\n"
			. "Rules:\n"
			. "- The scene must be ABOUT the shared interests, not merely mention "
			. "them. 'Jazz musicians aboard a submarine' works; 'a submarine, with "
			. "jazz playing' does not.\n"
			. "- Place exactly $entrantCount people, all facing the viewer.\n"
			. "- Flattering, not merely funny. People will see themselves in this "
			. "in front of colleagues.\n"
			. "- No nudity, no alcohol or drugs, no violence, no religious or "
			. "political imagery, nothing that reads as mockery of anyone in it.\n"
			. "- Describe setting, lighting and wardrobe. Do not describe faces, "
			. "ages, body types, skin tone or gender — the faces are supplied.\n"
			. "- Under 60 words.\n\n"
			. "Return ONLY valid JSON: {\"title\": string, \"prompt\": string}";

		try {
			$result = $llm->executeModel($instructions,
				array('interests' => $list),
				array(
					'temperature' => (float)Q_Config::get('Games', 'scenarios', 'temperature', 0.9),
					'response_format' => 'json',
					'timeout' => (int)Q_Config::get('Games', 'scenarios', 'timeout', 30)
				)
			);
		} catch (Exception $e) {
			Q::log('Games_Scenarios: generate failed: ' . $e->getMessage());
			return null;
		}

		$data = self::decode($result);
		if (!$data or empty($data['prompt'])) {
			return null;
		}
		return $data;
	}

	/**
	 * Suggestions to show two people right after they scan each other.
	 *
	 * Deliberately look-up-only by default. This runs at the moment of a scan,
	 * when both phones are waiting, and an LLM call there would make meeting
	 * somebody feel slow. A miss shows the interests without a scene, which is
	 * still the thing worth showing.
	 *
	 * @method suggest
	 * @static
	 * @param {array} $interests
	 * @param {integer} $entrantCount
	 * @param {integer} [$limit=3]
	 * @return {array}
	 */
	static function suggest(array $interests, $entrantCount, $limit = 3)
	{
		$out = array();
		$exact = self::forInterests($interests, $entrantCount, array(
			'generate' => Q_Config::get('Games', 'scenarios', 'generateOnScan', false)
		));
		if ($exact) {
			$out[] = self::export($exact);
		}

		// Subsets: any single shared interest already has a cached scene far more
		// often than the full combination does, and "you both like jazz" is a
		// perfectly good prompt on its own.
		foreach ($interests as $interest) {
			if (count($out) >= $limit) {
				break;
			}
			$one = self::forInterests(array($interest), $entrantCount,
				array('generate' => false));
			if ($one) {
				$out[] = self::export($one);
			}
		}
		return $out;
	}

	/**
	 * Warm the cache for combinations that are going to come up.
	 * Run before an event over its interest set; a hit at scan time is the
	 * difference between a suggestion appearing instantly and not at all.
	 * @method warm
	 * @static
	 * @param {array} $interests the event's whole interest list
	 * @param {array} [$sizes=array(2,3,4)]
	 * @param {integer} [$limit=200] stop after this many generations
	 * @return {integer} how many were written
	 */
	static function warm(array $interests, $sizes = array(2, 3, 4), $limit = 200)
	{
		$written = 0;
		// Singles first: they are what suggest() falls back to, and there are
		// few enough of them to always finish.
		foreach ($interests as $interest) {
			foreach ($sizes as $size) {
				if ($written >= $limit) {
					return $written;
				}
				if (self::forInterests(array($interest), $size)) {
					++$written;
				}
			}
		}
		// Then pairs, which is where the combinatorics start and why there is a
		// limit at all.
		$list = array_values($interests);
		for ($i = 0; $i < count($list); ++$i) {
			for ($j = $i + 1; $j < count($list); ++$j) {
				foreach ($sizes as $size) {
					if ($written >= $limit) {
						return $written;
					}
					if (self::forInterests(array($list[$i], $list[$j]), $size)) {
						++$written;
					}
				}
			}
		}
		return $written;
	}

	/**
	 * @method export
	 * @static
	 * @return {array}
	 */
	static function export($row)
	{
		return array(
			'hash' => $row->hash,
			'title' => $row->title,
			'prompt' => $row->prompt,
			'interests' => Q::json_decode($row->interests, true),
			'usageCount' => (int)$row->usageCount
		);
	}

	/**
	 * Pull JSON out of whatever shape the adapter returned.
	 * Adapters differ in how they wrap a response and some models still fence
	 * their JSON in backticks despite being told not to.
	 * @method decode
	 * @static
	 * @return {array|null}
	 */
	static function decode($result)
	{
		if (is_array($result)) {
			if (isset($result['prompt'])) {
				return $result;
			}
			foreach (array('text', 'content', 'output', 'data') as $k) {
				if (!empty($result[$k])) {
					$result = $result[$k];
					break;
				}
			}
		}
		if (!is_string($result)) {
			return null;
		}
		$text = trim($result);
		$text = preg_replace('/^```(?:json)?|```$/m', '', $text);
		$decoded = json_decode(trim($text), true);
		return is_array($decoded) ? $decoded : null;
	}
}
