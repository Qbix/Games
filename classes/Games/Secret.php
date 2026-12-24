<?php
/**
 * @module Games
 */
/**
 * Class representing 'Secret' rows in the 'Games' database — hidden shared state.
 * @class Games_Secret
 * @extends Base_Games_Secret
 */
class Games_Secret extends Base_Games_Secret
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
	 * @return {Games_Secret}
	 */
	static function __set_state(array $array)
	{
		$result = new Games_Secret();
		foreach ($array as $k => $v) {
			$result->$k = $v;
		}
		return $result;
	}
};
