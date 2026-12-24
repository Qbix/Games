<?php
/**
 * @module Games
 */
/**
 * Class representing 'Scenario' rows — a cached, LLM-written fantasy scene.
 * @class Games_Scenario
 * @extends Base_Games_Scenario
 */
class Games_Scenario extends Base_Games_Scenario
{
	function setUp()
	{
		parent::setUp();
	}

	/**
	 * The shape Games_Photo::composite() expects, so a generated scenario and a
	 * hand-made one are interchangeable everywhere downstream.
	 *
	 * A generated one has no base image and no slots — it only works in
	 * diffusion or hybrid mode, where the scene comes from the prompt. Callers
	 * check for 'slots' rather than assuming.
	 *
	 * @method toScenario
	 * @return {array}
	 */
	function toScenario()
	{
		return array(
			'id' => $this->hash,
			'title' => $this->title,
			'prompt' => $this->prompt,
			'generated' => true
		);
	}

	static function __set_state(array $array)
	{
		$result = new Games_Scenario();
		foreach ($array as $k => $v) {
			$result->$k = $v;
		}
		return $result;
	}
};
