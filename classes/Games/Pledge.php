<?php
/**
 * @module Games
 */
/**
 * Class representing 'Pledge' rows in the 'Games' database — off-chain mirror of a ContestContract pledge.
 * @class Games_Pledge
 * @extends Base_Games_Pledge
 */
class Games_Pledge extends Base_Games_Pledge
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
		$result = new Games_Pledge();
		foreach ($array as $k => $v) {
			$result->$k = $v;
		}
		return $result;
	}
};
