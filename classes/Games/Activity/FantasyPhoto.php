<?php
/**
 * @module Games
 */
/**
 * The fantasy group photo. A group huddles for one photo, faces are cut out and
 * composited into a scenario, the picture develops on screen, and then the group
 * argues about a caption and submits one. Strangers vote.
 *
 * The argument is the product. Six people negotiating what to write is what
 * makes this social rather than a photo filter, which is why a group submits one
 * caption rather than one each — see allowsResubmit() below. Per-person entries
 * are easier to build and probably livelier, and the honest way to settle it is
 * to run both at the same party rather than deciding from a desk. Set
 * `entrant: "user"` in config to try the other one.
 *
 * The photo is not the game. If the render pipeline is unavailable, this
 * degrades to a caption battle with no image and still works — which is also the
 * right way to test the huddle mechanic before commissioning any scenarios.
 *
 * @class Games_Activity_FantasyPhoto
 * @extends Games_Activity_CaptionBattle
 */
class Games_Activity_FantasyPhoto extends Games_Activity_CaptionBattle
{
	/**
	 * A shooting phase sits between grouping and submitting: the huddle happens,
	 * the shutter goes, the composites develop, and only then does anyone start
	 * writing. Opening captions while photos are still rendering means the first
	 * group to finish sets the tone for everyone.
	 * @method phases
	 * @return {array}
	 */
	function phases()
	{
		return array('waiting', 'grouping', 'shooting', 'submitting', 'voting', 'over');
	}

	function prompt($roundStream, $hostStream)
	{
		$prompt = parent::prompt($roundStream, $hostStream);
		$prompt['shoot'] = true;
		$prompt['minFaces'] = (int)Q_Config::get(
			'Games', 'games', 'fantasyPhoto', 'minFaces', 2
		);
		$prompt['maxFaces'] = (int)Q_Config::get(
			'Games', 'games', 'fantasyPhoto', 'maxFaces', 8
		);
		$prompt['aiAvailable'] = Games_Photo::aiAvailable();
		return $prompt;
	}

	/**
	 * A caption, plus the photo it belongs to.
	 *
	 * The image stream name is checked against the render job rather than
	 * trusted: it arrives from the client, and without the check a group could
	 * attach someone else's better photo to their own caption.
	 */
	function validate(array $content, $roundStream, $submissionId)
	{
		$validated = parent::validate($content, $roundStream, $submissionId);

		$imageStreamName = trim((string)Q::ifset($content, 'imageStreamName', ''));
		if ($imageStreamName) {
			// Checked, not trusted. It arrives from the client, and without this
			// a group could attach someone else's better photo to their caption.
			$image = Streams::fetchOne(
				null, $roundStream->publisherId, $imageStreamName
			);
			if (!$image
			or $image->getAttribute('roundStreamName') !== $roundStream->name) {
				throw new Games_Exception_BadSubmission(array(
					'reason' => 'that photo is not from this round'
				));
			}
			$groupStreamName = Games_Group::streamName($submissionId);
			$owner = $image->getAttribute('groupStreamName');
			if ($owner and $owner !== $groupStreamName) {
				throw new Games_Exception_BadSubmission(array(
					'reason' => 'that photo belongs to another group'
				));
			}
			$validated['imageStreamName'] = $imageStreamName;
		}
		return $validated;
	}

	/**
	 * One caption per group. The negotiation is the game; letting a group submit
	 * five removes the reason to negotiate.
	 */
	function allowsResubmit()
	{
		return false;
	}

	/**
	 * Captions stay hidden until voting opens, same as a plain caption battle.
	 * The photos do not — the whole room watching each composite land is half
	 * the fun, and a picture doesn't anchor anyone's writing the way reading
	 * someone else's joke does.
	 */
	function revealsEarly()
	{
		return false;
	}

	/**
	 * Everything a phone needs to render one group's tile: the caption if it is
	 * visible yet, and the photo, which always is.
	 * @method tile
	 * @param {Games_Submission} $submission
	 * @param {boolean} $revealed
	 * @return {array}
	 */
	function tile($submission, $revealed)
	{
		$content = json_decode($submission->content, true);
		$imageStreamName = Q::ifset($content, 'imageStreamName', '');
		$icon = null;
		if ($imageStreamName) {
			$image = Streams::fetchOne(
				null, $submission->publisherId, $imageStreamName
			);
			$icon = $image ? $image->iconUrl('1000x') : null;
		}
		return array(
			'icon' => $icon,
			'text' => $revealed ? Q::ifset($content, 'text', '') : null,
			'voteCount' => (int)$submission->voteCount
		);
	}
}
