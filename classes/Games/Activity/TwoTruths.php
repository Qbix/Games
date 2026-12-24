<?php
/**
 * @module Games
 */
/**
 * Two truths and a lie. Everyone submits three statements; the group votes on
 * which is the lie.
 *
 * The one place this differs structurally from the other activities: the vote
 * isn't a ranking, it's a guess against a stored answer. So score() ignores the
 * popularity total and asks how many people got it wrong — a good lie is one
 * nobody caught.
 *
 * The lie index lives in the submission content and is stripped before the
 * submission goes to any other client. See Games_Submission::exportArray.
 *
 * @class Games_Activity_TwoTruths
 * @extends Games_Activity
 */
class Games_Activity_TwoTruths extends Games_Activity
{
	function prompt($roundStream, $hostStream)
	{
		return array(
			'text' => 'Two true, one false. Make the false one plausible.',
			'statements' => 3
		);
	}

	function validate(array $content, $roundStream, $submissionId)
	{
		$statements = Q::ifset($content, 'statements', array());
		if (!is_array($statements) or count($statements) !== 3) {
			throw new Games_Exception_BadSubmission(array(
				'reason' => 'give exactly three statements'
			));
		}
		foreach ($statements as $i => $s) {
			$s = trim((string)$s);
			if ($s === '') {
				throw new Games_Exception_BadSubmission(array(
					'reason' => 'none of the three can be blank'
				));
			}
			$statements[$i] = mb_substr($s, 0, 200);
		}
		$lie = Q::ifset($content, 'lie', null);
		if (!is_numeric($lie) or $lie < 0 or $lie > 2) {
			throw new Games_Exception_BadSubmission(array(
				'reason' => 'mark which one is the lie'
			));
		}
		return array(
			'statements' => array_values($statements),
			'lie' => (int)$lie
		);
	}

	function score($submission, $total, $roundStream)
	{
		// A point per person who guessed wrong. Users_Vote stores the guessed
		// index as the value, so the aggregate is not what we want here — count
		// the individual votes that missed.
		$content = json_decode($submission->content, true);
		$lie = (int)Q::ifset($content, 'lie', 0);

		$forId = Games_Submission::voteId(
			$submission->publisherId, $submission->roundStreamName,
			$submission->submissionId
		);
		$votes = Users_Vote::select('value')->where(array(
			'forType' => 'Games/submission',
			'forId' => $forId
		))->fetchAll(PDO::FETCH_COLUMN, 0);

		$fooled = 0;
		foreach ($votes as $value) {
			if ((int)$value !== $lie) {
				++$fooled;
			}
		}
		return (float)$fooled;
	}

	function allowsResubmit()
	{
		return false;
	}
}
