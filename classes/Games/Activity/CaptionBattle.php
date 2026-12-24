<?php
/**
 * @module Games
 */
/**
 * Caption battle. A prompt on the big screen, groups submit one caption each,
 * everyone votes.
 *
 * The plan is right that this should be built before the photo pipeline. It is
 * the fantasy photo game with the expensive, unsolved part removed, and it tests
 * the thing that actually needs testing — whether six people will huddle and
 * argue about what to write. If they won't, no amount of image quality saves it.
 *
 * @class Games_Activity_CaptionBattle
 * @extends Games_Activity
 */
class Games_Activity_CaptionBattle extends Games_Activity
{
	function prompt($roundStream, $hostStream)
	{
		// Prompts come from a category stream on the event, so an organizer can
		// brand them, in the order the organizer set. Falling back to config
		// means a round still runs at a venue nobody prepared.
		$prompts = Games_Activity_CaptionBattle::promptsFor($hostStream);
		if (!$prompts) {
			$prompts = Q_Config::get('Games', 'games', 'captionBattle', 'prompts', array(
				'The moment it all went wrong',
				'What the group chat never saw',
				'Caption this like it is a museum plaque'
			));
		}
		$used = (int)$roundStream->getAttribute('promptIndex', 0);
		return array(
			'text' => $prompts[$used % count($prompts)],
			'maxLength' => (int)Q_Config::get(
				'Games', 'games', 'captionBattle', 'maxLength', 140
			)
		);
	}

	static function promptsFor($hostStream)
	{
		$categoryName = $hostStream->name . '/prompts';
		list($relations, $streams) = Streams::related(
			null, $hostStream->publisherId, $categoryName, true,
			array('type' => 'Games/prompts', 'limit' => 50, 'ascending' => true, 'skipAccess' => true)
		);
		$prompts = array();
		foreach ($streams as $stream) {
			$prompts[] = $stream->content ? $stream->content : $stream->title;
		}
		return $prompts;
	}

	function validate(array $content, $roundStream, $submissionId)
	{
		$text = trim((string)Q::ifset($content, 'text', ''));
		if ($text === '') {
			throw new Games_Exception_BadSubmission(array(
				'reason' => 'write something first'
			));
		}
		$max = (int)Q::ifset(
			$roundStream->getAttribute('prompt', array()), 'maxLength', 140
		);
		if (mb_strlen($text) > $max) {
			throw new Games_Exception_BadSubmission(array(
				'reason' => "keep it under $max characters"
			));
		}
		return array('text' => $text);
	}

	function allowsResubmit()
	{
		// One caption per group. The negotiation is the game; letting a group
		// submit five removes the reason to negotiate.
		return false;
	}
}
