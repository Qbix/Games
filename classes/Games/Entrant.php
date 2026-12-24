<?php
/**
 * @module Games
 */
/**
 * Class representing 'Entrant' rows in the 'Games' database — a competitor in a tournament, either a user or a team.
 * @class Games_Entrant
 * @extends Base_Games_Entrant
 */
class Games_Entrant extends Base_Games_Entrant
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
		$result = new Games_Entrant();
		foreach ($array as $k => $v) {
			$result->$k = $v;
		}
		return $result;
	}
};
