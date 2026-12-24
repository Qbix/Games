<?php
/**
 * @module Games
 */
/**
 * What a game sub-plugin implements. Subclass this, put the class name in
 * Games/games/{gameId}/engine config, and the Games plugin handles turns,
 * concurrency, persistence, private delivery, clocks, ratings and results.
 *
 * An engine is pure: it receives state and returns state. It must not touch
 * the database, post messages, or read $_REQUEST. That keeps engines testable
 * in isolation and keeps the authority for what gets persisted in one place.
 *
 * @class Games_Engine
 * @abstract
 */
abstract class Games_Engine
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
	 * Build the opening position.
	 *
	 * Return an array with:
	 *   'state'   => array   public state, goes in stream attributes (or an
	 *                        extend table if over ~800 bytes, since the
	 *                        attributes column is varchar(1023))
	 *   'private' => array   userId => array, goes in games_player_state, one row each,
	 *                        never visible to anyone else
	 *   'secret'  => array   hidden shared state (undealt deck, solution word),
	 *                        goes in games_secret, visible to nobody
	 *   'turn'    => string  userId or teamId to move first
	 *
	 * $seed is the committed shuffle seed. Use Games::shuffle($deck, $seed)
	 * rather than shuffle() so the deal can be verified after the reveal.
	 *
	 * @method setup
	 * @param {array} $userIds in seating order
	 * @param {array} $teams teamId => array of userIds, empty for free-for-all
	 * @param {string} $seed
	 * @return {array}
	 */
	abstract function setup(array $userIds, array $teams, $seed);

	/**
	 * Apply one move, or throw if it is illegal.
	 *
	 * Turn order and concurrency are already settled before this is called, so
	 * an engine only has to answer whether the move itself is legal in this
	 * position. Throw Games_Exception_IllegalMove with a reason for anything
	 * that isn't.
	 *
	 * Return an array with:
	 *   'state'    => array   the new public state
	 *   'private'  => array   userId => array, only for players whose private
	 *                         state changed. Omitted players keep theirs.
	 *   'secret'   => array   the new hidden shared state, or null to leave it
	 *   'turn'     => string  whose move it is now
	 *   'over'     => bool
	 *   'outcome'  => string  win, draw, abandoned (only when over)
	 *   'winners'  => array   userIds or teamIds (only when over)
	 *   'content'  => string  short human-readable move description for the
	 *                         message body, e.g. "Nf3" or "played the 7 of hearts"
	 *   'public'   => array   what goes in message instructions. This is what
	 *                         spectators and opponents see, so a card game puts
	 *                         the played card here and not the rest of the hand.
	 *
	 * @method apply
	 * @param {array} $state current public state
	 * @param {string} $userId who is moving
	 * @param {array} $move the client's move, unvalidated
	 * @param {array} $private that player's private state
	 * @param {array} $secret the hidden shared state
	 * @return {array}
	 */
	abstract function apply(array $state, $userId, array $move, array $private, array $secret);

	/**
	 * Legal moves for a player, used for hints, highlighting, and bots.
	 * Optional; return null if enumerating is impractical for this game.
	 * @method legalMoves
	 * @return {array|null}
	 */
	function legalMoves(array $state, $userId, array $private)
	{
		return null;
	}

	/**
	 * Called when a player's clock runs out. Default forfeits. Override for
	 * games where a timeout passes the turn instead of ending the match.
	 * @method timeout
	 * @return {array} same shape as apply()
	 */
	function timeout(array $state, $userId, array $secret)
	{
		return array(
			'state' => $state,
			'turn' => '',
			'over' => true,
			'outcome' => 'timeout',
			'winners' => array(),
			'content' => 'ran out of time',
			'public' => array('timedOut' => $userId)
		);
	}

	/**
	 * Redact public state for one viewer. Default returns it unchanged.
	 * Override when the public state legitimately contains something a
	 * particular seat shouldn't see yet, e.g. a face-down river card.
	 * @method visible
	 * @return {array}
	 */
	function visible(array $state, $userId)
	{
		return $state;
	}
}
