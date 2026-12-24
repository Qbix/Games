<?php
/**
 * @module Games
 */
/**
 * Class representing 'TournamentRound' rows in the 'Games' database
 * You can create an object of this class either to
 * access its non-static methods, or to actually
 * represent a tournament_round row in the Games database.
 *
 * @class Games_TournamentRound
 * @extends Base_Games_TournamentRound
 */
class Games_TournamentRound extends Base_Games_TournamentRound
{
	/**
	 * The setUp() method is called the first time
	 * an object of this class is constructed.
	 * @method setUp
	 */
	function setUp()
	{
		parent::setUp();
		// INSERT YOUR CODE HERE
		// e.g. $this->hasMany(...) and stuff like that.
	}

	/*
	 * Add any Games_TournamentRound methods here, whether public or not
	 */

	/**
	 * @method getAllExtras
	 * @return {array}
	 */
	function getAllExtras()
	{
		return empty($this->extra) ? array() : json_decode($this->extra, true);
	}

	/**
	 * @method setExtra
	 */
	function setExtra($name, $value = null)
	{
		$extra = $this->getAllExtras();
		if (is_array($name)) {
			foreach ($name as $k => $v) {
				$extra[$k] = $v;
			}
		} else {
			$extra[$name] = $value;
		}
		$this->extra = Q::json_encode($extra, Q::JSON_FORCE_OBJECT);
		return $this;
	}

	 
	/**
	 * Implements the __set_state method, so it can work with
	 * with var_export and be re-imported successfully.
	 * @method __set_state
	 * @static
	 * @param {array} $array
	 * @return {Games_TournamentRound} Class instance
	 */
	static function __set_state(array $array) {
		$result = new Games_TournamentRound();
		foreach($array as $k => $v)
			$result->$k = $v;
		return $result;
	}
};