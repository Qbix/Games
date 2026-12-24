<?php
/**
 * @module Games
 */
/**
 * Class representing 'PlayerState' rows in the 'Games' database — private per-player state.
 * @class Games_PlayerState
 * @extends Base_Games_PlayerState
 */
class Games_PlayerState extends Base_Games_PlayerState
{
	/**
	 * @method setUp
	 */
	function setUp()
	{
		parent::setUp();
	}

	/**
	 * Implements the __set_state method, so it can work with
	 * with var_export and be re-imported successfully.
	 * @method __set_state
	 * @static
	 * @param {array} $array
	 * @return {Games_PlayerState}
	 */
	static function __set_state(array $array)
	{
		$result = new Games_PlayerState();
		foreach ($array as $k => $v) {
			$result->$k = $v;
		}
		return $result;
	}
};
