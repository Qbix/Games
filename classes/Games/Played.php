<?php
/**
 * @module Games
 */
/**
 * Class representing 'Played' rows in the 'Games' database — per-player match history.
 * @class Games_Played
 * @extends Base_Games_Played
 */
class Games_Played extends Base_Games_Played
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
	 * @return {Games_Played}
	 */
	static function __set_state(array $array)
	{
		$result = new Games_Played();
		foreach ($array as $k => $v) {
			$result->$k = $v;
		}
		return $result;
	}
};
