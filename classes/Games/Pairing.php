<?php
/**
 * @module Games
 */
/**
 * Class representing 'Pairing' rows in the 'Games' database — one match within a round.
 * @class Games_Pairing
 * @extends Base_Games_Pairing
 */
class Games_Pairing extends Base_Games_Pairing
{
	/**
	 * @method setUp
	 */
	function setUp()
	{
		parent::setUp();
	}

	/**
	 * The Games/game stream created for this pairing, if there is one.
	 * @method gameStream
	 * @param {string} $asUserId
	 * @return {Streams_Stream|null}
	 */
	function gameStream($asUserId)
	{
		if (!$this->gameStreamName) {
			return null;
		}
		return Streams::fetchOne(
			$asUserId, $this->gamePublisherId, $this->gameStreamName
		);
	}

	/**
	 * Whether this pairing is a bye. A bye has no opponent, no game, and no loser.
	 * @method isBye
	 * @return {boolean}
	 */
	function isBye()
	{
		return !$this->entrantB;
	}

	/**
	 * @method __set_state
	 * @static
	 */
	static function __set_state(array $array)
	{
		$result = new Games_Pairing();
		foreach ($array as $k => $v) {
			$result->$k = $v;
		}
		return $result;
	}
};
