<?php
/**
 * @module Games
 */
/**
 * The second engine.
 *
 * Games_Engine is for matches: turns, moves, private hands, a winner. Nothing
 * in Tier A or B of the catalog works that way. Those games are: show a prompt,
 * collect submissions, vote, rank. That is a different shape and pretending
 * otherwise would mean a turn engine where the turn is always "everyone" and a
 * move is always "submit", which is a worse description of what's happening.
 *
 * So: two kinds of sub-plugin, declared in config.
 *
 *   "kind": "match"     → subclass Games_Engine, instance is Games/game/{id}
 *   "kind": "activity"  → subclass Games_Activity, instance is Games/round/{id}
 *
 * Everything around both — events, check-in, groups, teams, voting, standings,
 * the big screen — is shared.
 *
 * An activity differs from its neighbours in only three places, which is why
 * four of the catalog's games are a config entry and about thirty lines each:
 *
 *   prompt()   what the round shows
 *   validate() what a submission has to look like
 *   score()    how votes become points
 *
 * @class Games_Activity
 * @abstract
 */
abstract class Games_Activity
{
	/**
	 * @property $gameId
	 * @type string
	 */
	public $gameId;

	function __construct($gameId)
	{
		$this->gameId = $gameId;
	}

	/**
	 * What this round asks people to do. Shown on phones and on the big screen.
	 *
	 * Called once when the round opens and stored in the round stream's
	 * attributes, not called per viewer — a prompt that differs between two
	 * people looking at the same projector is a bug, and generating it per
	 * request makes that easy to write by accident.
	 *
	 * @method prompt
	 * @param {Streams_Stream} $roundStream
	 * @param {Streams_Stream} $hostStream
	 * @return {array} whatever the game's tool needs to render, JSON-serializable
	 */
	abstract function prompt($roundStream, $hostStream);

	/**
	 * Check a submission, or throw. Return the normalized content to store.
	 *
	 * Throw Games_Exception_BadSubmission with a reason the player can read.
	 * This runs server-side and is the only validation that counts.
	 *
	 * @method validate
	 * @param {array} $content what the client sent
	 * @param {Streams_Stream} $roundStream
	 * @param {string} $submissionId the entrant
	 * @return {array} normalized content
	 */
	abstract function validate(array $content, $roundStream, $submissionId);

	/**
	 * Turn a submission's votes into points.
	 *
	 * Default is the vote count, which is right for anything ranked by
	 * popularity. Override for games where being correct matters more than
	 * being liked — a trivia answer is scored against a key, not a crowd.
	 *
	 * @method score
	 * @param {Games_Submission} $submission
	 * @param {Users_Total} $total the aggregated votes, or null if none
	 * @param {Streams_Stream} $roundStream
	 * @return {float}
	 */
	function score($submission, $total, $roundStream)
	{
		return $total ? (float)$total->voteCount : 0.0;
	}

	/**
	 * Who may vote on a submission.
	 *
	 * Default forbids voting for your own entry, which for a group submission
	 * means nobody in the group. Without this the game is won by the largest
	 * group, which is a headcount, not a contest.
	 *
	 * @method canVote
	 * @param {Games_Submission} $submission
	 * @param {string} $userId
	 * @param {Streams_Stream} $roundStream
	 * @return {boolean}
	 */
	function canVote($submission, $userId, $roundStream)
	{
		if ($submission->byUserId === $userId) {
			return false;
		}
		if ($submission->entrantType === 'user') {
			return $submission->submissionId !== $userId;
		}
		return !in_array($userId, Games_Group::members(
			$roundStream->publisherId,
			Games_Group::streamName($submission->submissionId)
		), true);
	}

	/**
	 * Whatever else this activity's tool needs to draw for one viewer, beyond
	 * the round and the entries. Interest bingo returns the viewer's card here.
	 * Nothing in it may carry another person's private data.
	 *
	 * @method clientState
	 * @param {Streams_Stream} $roundStream
	 * @param {Streams_Stream|null} $hostStream
	 * @param {string} $userId '' for the anonymous public
	 * @return {array}
	 */
	function clientState($roundStream, $hostStream, $userId)
	{
		return array();
	}

	/**
	 * The ordered phases this game moves through.
	 *
	 * Declared rather than hardcoded in the round handler, because a game with a
	 * step of its own — shooting a photo, drawing, a countdown — cannot express
	 * that otherwise, and bolting extra states onto the handler for one game is
	 * how the handler stops being about rounds.
	 *
	 * 'submitting' and 'voting' must both appear; Games/submit and Games/vote
	 * check for them by name.
	 *
	 * @method phases
	 * @return {array}
	 */
	function phases()
	{
		return array('waiting', 'grouping', 'submitting', 'voting', 'over');
	}

	/**
	 * Whether one entrant may hold more than one submission in a round.
	 * @method allowsResubmit
	 * @return {boolean}
	 */
	function allowsResubmit()
	{
		return true;
	}

	/**
	 * Whether submissions are visible before the voting phase opens.
	 *
	 * Default false. Showing entries as they land means late submitters read the
	 * early ones first, and in a caption game that converges everybody on the
	 * same joke.
	 *
	 * @method revealsEarly
	 * @return {boolean}
	 */
	function revealsEarly()
	{
		return false;
	}

	/**
	 * Called when a round closes, before standings are written. Use for any
	 * end-of-round bookkeeping the format needs — bingo checking a card,
	 * a duel comparing two answers.
	 * @method finish
	 * @param {Streams_Stream} $roundStream
	 * @param {array} $submissions Games_Submission rows, ranked
	 * @return {void}
	 */
	function finish($roundStream, array $submissions)
	{
	}

	/**
	 * Instantiate the activity registered for a gameId.
	 * @method forGame
	 * @static
	 * @param {string} $gameId
	 * @return {Games_Activity}
	 */
	static function forGame($gameId)
	{
		static $cache = array();
		if (isset($cache[$gameId])) {
			return $cache[$gameId];
		}
		$config = Q_Config::get('Games', 'games', $gameId, null);
		if (!$config) {
			throw new Games_Exception_NoSuchGame(compact('gameId'));
		}
		if (Q::ifset($config, 'kind', 'match') !== 'activity') {
			throw new Q_Exception_BadValue(array(
				'internal' => "Games/games/$gameId/kind",
				'problem' => "$gameId is a match game; use Games::engine()"
			));
		}
		$className = Q_Config::expect('Games', 'games', $gameId, 'activity');
		if (!class_exists($className, true)) {
			throw new Q_Exception_MissingClass(array('className' => $className));
		}
		$activity = new $className($gameId);
		if (!($activity instanceof Games_Activity)) {
			throw new Q_Exception_BadValue(array(
				'internal' => "Games/games/$gameId/activity",
				'problem' => "$className must extend Games_Activity"
			));
		}
		return $cache[$gameId] = $activity;
	}
}
