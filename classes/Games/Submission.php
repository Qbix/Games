<?php
/**
 * @module Games
 */
/**
 * Class representing 'Submission' rows in the 'Games' database.
 * @class Games_Submission
 * @extends Base_Games_Submission
 */
class Games_Submission extends Base_Games_Submission
{
	function setUp()
	{
		parent::setUp();
	}

	/**
	 * The forId used for votes, so users_total aggregates per submission.
	 * @method voteId
	 * @static
	 * @return {string}
	 */
	static function voteId($publisherId, $roundStreamName, $submissionId)
	{
		return implode("\t", array($publisherId, $roundStreamName, $submissionId));
	}

	/**
	 * What a client may see of this submission.
	 *
	 * Two things are stripped. The lie index in two-truths, obviously. And the
	 * content of anything not yet revealed — a caption battle that shows entries
	 * as they land converges everyone on the first joke, and a duel that shows
	 * one answer before the other arrives isn't a duel.
	 *
	 * @method exportArray
	 * @param {array} $options
	 * @param {string} [$options.asUserId]
	 * @param {boolean} [$options.revealed=false] show the content
	 * @param {boolean} [$options.answers=false] show the answer key too (the lie in two-truths), which only a finished round does
	 * @return {array}
	 */
	function exportArray($options = array())
	{
		$asUserId = Q::ifset($options, 'asUserId', null);
		$revealed = !empty($options['revealed']);
		$answers = !empty($options['answers']);
		$mine = ($asUserId and $asUserId === $this->byUserId);

		$result = array(
			'submissionId' => $this->submissionId,
			'entrantType' => $this->entrantType,
			'gameId' => $this->gameId,
			'streamName' => $this->streamName,
			'voteCount' => (int)$this->voteCount,
			'score' => (float)$this->score,
			'state' => $this->state,
			'insertedTime' => $this->insertedTime
		);
		if (!$revealed and !$mine) {
			$result['content'] = null;
			$result['hidden'] = true;
			return $result;
		}
		$content = json_decode($this->content, true);
		if (is_array($content)) {
			// The answer key never leaves the server until the round closes.
			// Voting is when content is revealed and the key must still be
			// hidden, so it is a separate switch from $revealed.
			if (!$answers) {
				unset($content['lie'], $content['answer']);
			}
		}
		$result['content'] = $content;
		return $result;
	}

	/**
	 * Recompute score from votes and persist it.
	 *
	 * voteCount is denormalized onto the row because the projector re-reads the
	 * ranking every second, and joining users_total per entry to render a top
	 * ten is the wrong shape for that. users_total stays the source of truth;
	 * this is a cache with one writer.
	 *
	 * @method rescore
	 * @param {Games_Activity} $activity
	 * @param {Streams_Stream} $roundStream
	 * @return {float}
	 */
	function rescore($activity, $roundStream)
	{
		$total = new Users_Total();
		$total->forType = 'Games/submission';
		$total->forId = self::voteId(
			$this->publisherId, $this->roundStreamName, $this->submissionId
		);
		$found = $total->retrieve();

		$this->voteCount = $found ? (int)$total->voteCount : 0;
		$this->score = $activity->score($this, $found ? $total : null, $roundStream);
		$this->save();
		return (float)$this->score;
	}

	/**
	 * Ranked submissions for a round.
	 * @method forRound
	 * @static
	 * @param {string} $publisherId
	 * @param {string} $roundStreamName
	 * @param {integer} [$limit=100]
	 * @return {array}
	 */
	static function forRound($publisherId, $roundStreamName, $limit = 100)
	{
		return Games_Submission::select('*')->where(array(
			'publisherId' => $publisherId,
			'roundStreamName' => $roundStreamName,
			'state' => array('submitted', 'approved')
		))->orderBy('score', false)->limit($limit)->fetchDbRows();
	}

	/**
	 * @method __set_state
	 * @static
	 */
	static function __set_state(array $array)
	{
		$result = new Games_Submission();
		foreach ($array as $k => $v) {
			$result->$k = $v;
		}
		return $result;
	}
};
