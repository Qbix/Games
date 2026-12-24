<?php
/**
 * @module Games
 */
/**
 * Class representing 'Standing' rows in the 'Games' database — one entrant's result at one event, for trajectory across a series.
 * @class Games_Standing
 * @extends Base_Games_Standing
 */
class Games_Standing extends Base_Games_Standing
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
		$result = new Games_Standing();
		foreach ($array as $k => $v) {
			$result->$k = $v;
		}
		return $result;
	}
};
