<?php
/**
 * @module Games
 */
/**
 * Icebreaker duel. Two people scan each other, both get the same question, both
 * answer, both see the answers at once.
 *
 * The cheapest game in the catalog and the one that most directly serves the
 * problem the deck opens with. Scoring is off by default — the artifact is that
 * two strangers now have something to talk about, and putting points on it turns
 * a conversation into a competition.
 *
 * @class Games_Activity_IcebreakerDuel
 * @extends Games_Activity
 */
class Games_Activity_IcebreakerDuel extends Games_Activity
{
	function prompt($roundStream, $hostStream)
	{
		$questions = Q_Config::get('Games', 'games', 'icebreakerDuel', 'questions', array(
			'What did you think this event was going to be?',
			'What is the last thing you changed your mind about?',
			'What are you avoiding right now?'
		));
		// Seeded by the round so the pair gets a stable question, and so both
		// devices compute the same one without a round trip.
		$seed = crc32($roundStream->name);
		return array('text' => $questions[$seed % count($questions)]);
	}

	function validate(array $content, $roundStream, $submissionId)
	{
		$text = trim((string)Q::ifset($content, 'text', ''));
		if ($text === '') {
			throw new Games_Exception_BadSubmission(array(
				'reason' => 'answer the question first'
			));
		}
		return array('text' => mb_substr($text, 0, 500));
	}

	function score($submission, $total, $roundStream)
	{
		// Both answers score equally. There is no winner here on purpose.
		return 1.0;
	}

	function revealsEarly()
	{
		// Simultaneous reveal: neither answer is visible until both have landed.
		// Games_Submission::revealed() enforces it; this only declares intent.
		return false;
	}

	function allowsResubmit()
	{
		return false;
	}
}
