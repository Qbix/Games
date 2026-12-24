<?php
/**
 * @module Games
 */
/**
 * Interest bingo. A 5x5 card built from the event's branded interest set. You
 * fill a square by scanning someone who has that interest.
 *
 * The strongest game in Tier A, because every square is a conversation with a
 * stranger and the scan requirement means it can't be played from a chair.
 *
 * Squares are filled by reading games_scan, not by the client claiming them. A
 * client-side claim would be trivially forged, and the whole point of the game
 * is that the squares are evidence.
 *
 * @class Games_Activity_InterestBingo
 * @extends Games_Activity
 */
class Games_Activity_InterestBingo extends Games_Activity
{
	function prompt($roundStream, $hostStream)
	{
		return array(
			'text' => 'Find someone for each square. Scan them to fill it.',
			'size' => (int)Q_Config::get('Games', 'games', 'interestBingo', 'size', 5)
		);
	}

	/**
	 * Build one player's card. Deterministic per (round, user), so a reload
	 * doesn't reshuffle the board out from under them.
	 * @method card
	 * @param {Streams_Stream} $roundStream
	 * @param {Streams_Stream} $hostStream
	 * @param {string} $userId
	 * @return {array} list of interest titles, row-major
	 */
	function card($roundStream, $hostStream, $userId)
	{
		$size = (int)Q_Config::get('Games', 'games', 'interestBingo', 'size', 5);
		$needed = $size * $size;
		$interests = array_values(Games_Event::interests($hostStream));
		if (count($interests) < $needed) {
			throw new Games_Exception_BadSubmission(array(
				'reason' => 'this event has fewer interests than the card has squares'
			));
		}
		$seed = hash('sha256', $roundStream->name . ':' . $userId);
		$shuffled = Games::shuffle($interests, $seed);
		return array_slice($shuffled, 0, $needed);
	}

	/**
	 * Which squares this player has actually filled, from the scan graph.
	 * @method filled
	 * @return {array} square index => userId who filled it
	 */
	function filled($roundStream, $hostStream, $userId)
	{
		$card = $this->card($roundStream, $hostStream, $userId);
		$met = Games_Event::met($hostStream, $userId);
		if (!$met) {
			return array();
		}
		// One pass over everyone they met, collecting interests, so a full card
		// is one query per person met rather than one per square per person.
		$byInterest = array();
		foreach ($met as $otherId) {
			foreach (Games_Event::interestsOf($hostStream, $otherId) as $key => $title) {
				if (!isset($byInterest[$key])) {
					$byInterest[$key] = $otherId;
				}
			}
		}
		$filled = array();
		foreach ($card as $i => $title) {
			$key = Q_Utils::normalize($title);
			if (isset($byInterest[$key])) {
				$filled[$i] = $byInterest[$key];
			}
		}
		return $filled;
	}

	/**
	 * Squares are evidence, so there is nothing to vote on and no voting phase.
	 * @method phases
	 * @return {array}
	 */
	function phases()
	{
		return array('waiting', 'submitting', 'over');
	}

	function canVote($submission, $userId, $roundStream)
	{
		return false;
	}

	function validate(array $content, $roundStream, $submissionId)
	{
		// The payload is ignored. A bingo submission is a claim, and what the
		// claim is worth is read from the scan graph, never from the client.
		$hostStreamName = $roundStream->getAttribute('hostStreamName');
		$host = $hostStreamName
			? Streams::fetchOne($submissionId, $roundStream->publisherId, $hostStreamName)
			: null;
		if (!$host) {
			throw new Games_Exception_BadSubmission(array(
				'reason' => 'this round has no event to read scans from'
			));
		}
		$squares = count($this->filled($roundStream, $host, $submissionId));
		if ($squares < 1) {
			throw new Games_Exception_BadSubmission(array(
				'reason' => 'scan somebody first, so there is a square to claim'
			));
		}
		return array('claimed' => true, 'squares' => $squares);
	}

	function clientState($roundStream, $hostStream, $userId)
	{
		if (!$userId or !$hostStream) {
			return array();
		}
		try {
			$card = $this->card($roundStream, $hostStream, $userId);
		} catch (Games_Exception_BadSubmission $e) {
			return array('error' => $e->getMessage());
		}
		$filled = array();
		foreach ($this->filled($roundStream, $hostStream, $userId) as $i => $otherId) {
			$filled[$i] = Streams::displayName($otherId, array('short' => true, 'html' => false));
		}
		return array('card' => $card, 'filled' => $filled);
	}

	function score($submission, $total, $roundStream)
	{
		$content = json_decode($submission->content, true);
		return (float)Q::ifset($content, 'squares', 0);
	}
}
