<?php
/**
 * @module Games
 */
/**
 * Class representing 'Scan' rows in the 'Games' database — one scan event — who scanned whom, at which event.
 * @class Games_Scan
 * @extends Base_Games_Scan
 */
class Games_Scan extends Base_Games_Scan
{
	/**
	 * @method setUp
	 */
	function setUp()
	{
		parent::setUp();
	}

	/**
	 * @method __set_state
	 * @static
	 */
	static function __set_state(array $array)
	{
		$result = new Games_Scan();
		foreach ($array as $k => $v) {
			$result->$k = $v;
		}
		return $result;
	}
};
