<?php
/**
 * @module Games
 */
/**
 * Groups: the people physically together right now.
 *
 * Kept distinct from teams on purpose, and the plan is right to insist on it.
 * A group is who is standing in this huddle, formed by scanning, and it lasts
 * one round. A team is a competitive unit that persists across rounds and is
 * joined deliberately. Collapsing the two makes the second round of a speed
 * networking event impossible to express.
 *
 * @class Games_Group
 * @abstract
 */
abstract class Games_Group
{
	/**
	 * Form a group from a set of people who have scanned each other.
	 *
	 * Takes the connected component containing $userId rather than only the
	 * people they personally scanned: in a huddle of six, one phone gets passed
	 * around and everyone ends up connected, but not everyone scans everyone.
	 * Requiring a complete graph would produce groups of two.
	 *
	 * @method form
	 * @static
	 * @param {Streams_Stream} $roundStream
	 * @param {Streams_Stream} $hostStream
	 * @param {string} $userId
	 * @param {integer} [$maxSize=0] 0 for no limit
	 * @return {Streams_Stream} the group stream
	 */
	static function form($roundStream, $hostStream, $userId, $maxSize = 0)
	{
		$existing = self::forUser($roundStream, $userId);
		if ($existing) {
			return $existing;
		}
		$members = self::component($hostStream, $userId, $roundStream->name, $maxSize);

		$group = Streams::create($userId, $roundStream->publisherId, 'Games/group', array(
			'title' => 'Group',
			'attributes' => Q::json_encode(array(
				'roundStreamName' => $roundStream->name,
				'formedTime' => time()
			))
		), array(
			'relate' => array(
				'publisherId' => $roundStream->publisherId,
				'streamName' => $roundStream->name,
				'type' => 'Games/groups',
				'weight' => time()
			),
			'skipAccess' => true
		));

		foreach ($members as $memberId) {
			$group->join(array('userId' => $memberId, 'subscribed' => true));
		}

		$roundStream->post($userId, array(
			'type' => 'Games/round/grouped',
			'content' => '',
			'instructions' => Q::json_encode(array(
				'groupStreamName' => $group->name,
				'size' => count($members)
			))
		), true);

		return $group;
	}

	/**
	 * The connected component of the scan graph containing $userId, restricted
	 * to scans made during this round.
	 *
	 * Breadth-first with a cap, because at a busy event the whole room is one
	 * component by the end of the night and "everyone who has ever met anyone
	 * you met" is not a huddle.
	 *
	 * @method component
	 * @static
	 * @return {array} userIds, including $userId
	 */
	static function component($hostStream, $userId, $roundStreamName, $maxSize = 0)
	{
		$cap = $maxSize ?: (int)Q_Config::get('Games', 'group', 'maxSize', 8);
		$seen = array($userId => true);
		$queue = array($userId);

		while ($queue and count($seen) < $cap) {
			$current = array_shift($queue);
			foreach (self::neighbors($hostStream, $current, $roundStreamName) as $other) {
				if (isset($seen[$other])) {
					continue;
				}
				$seen[$other] = true;
				$queue[] = $other;
				if (count($seen) >= $cap) {
					break;
				}
			}
		}
		return array_keys($seen);
	}

	/**
	 * Everyone who scanned, or was scanned by, this user during this round.
	 * @method neighbors
	 * @static
	 * @return {array}
	 */
	static function neighbors($hostStream, $userId, $roundStreamName)
	{
		$criteria = array(
			'publisherId' => $hostStream->publisherId,
			'hostStreamName' => $hostStream->name,
			'scope' => 'person'
		);
		if ($roundStreamName) {
			$criteria['roundStreamName'] = $roundStreamName;
		}
		$out = Games_Scan::select('scannedId')
			->where($criteria + array('scannerId' => $userId))
			->fetchAll(PDO::FETCH_COLUMN, 0);
		$in = Games_Scan::select('scannerId')
			->where($criteria + array('scannedId' => $userId))
			->fetchAll(PDO::FETCH_COLUMN, 0);
		return array_values(array_unique(array_merge($out, $in)));
	}

	/**
	 * The group this user is in for this round, if any.
	 * @method forUser
	 * @static
	 * @return {Streams_Stream|null}
	 */
	static function forUser($roundStream, $userId)
	{
		$rows = Streams_RelatedTo::select('fromStreamName')->where(array(
			'toPublisherId' => $roundStream->publisherId,
			'toStreamName' => $roundStream->name,
			'type' => 'Games/groups'
		))->fetchAll(PDO::FETCH_COLUMN, 0);
		if (!$rows) {
			return null;
		}
		$mine = Streams_Participant::select('streamName')->where(array(
			'publisherId' => $roundStream->publisherId,
			'streamName' => $rows,
			'userId' => $userId,
			'state' => 'participating'
		))->fetchAll(PDO::FETCH_COLUMN, 0);
		if (!$mine) {
			return null;
		}
		return Streams::fetchOne($userId, $roundStream->publisherId, $mine[0]);
	}

	/**
	 * Full stream name from the short id stored on a submission.
	 * Group streams get auto-generated names, so the last segment is the id.
	 * @method streamName
	 * @static
	 * @return {string}
	 */
	static function streamName($submissionId)
	{
		return 'Games/group/' . $submissionId;
	}

	/**
	 * Short id from a full group stream name.
	 * @method idOf
	 * @static
	 * @return {string}
	 */
	static function idOf($groupStreamName)
	{
		return substr($groupStreamName, strrpos($groupStreamName, '/') + 1);
	}

	/**
	 * The userIds in a group.
	 * @method members
	 * @static
	 * @return {array}
	 */
	static function members($publisherId, $groupStreamName)
	{
		return Streams_Participant::getUserIds(
			$publisherId, $groupStreamName, 'participating'
		);
	}

	/**
	 * Reshuffle for the next round: partition everyone present into groups,
	 * preferring people who haven't met.
	 *
	 * Greedy, and deliberately so. Optimal partitioning by novelty is a set-cover
	 * problem, and this runs between two rounds of a party with people standing
	 * around waiting — a good answer now beats the best answer in a minute.
	 *
	 * @method reshuffle
	 * @static
	 * @param {Streams_Stream} $roundStream the NEW round
	 * @param {Streams_Stream} $hostStream
	 * @param {integer} [$size=4]
	 * @return {array} list of groups, each a list of userIds
	 */
	static function reshuffle($roundStream, $hostStream, $size = 4)
	{
		$present = Streams_Participant::getUserIds(
			$hostStream->publisherId, $hostStream->name, 'participating'
		);
		shuffle($present);

		// Adjacency once, up front. Doing it inside the placement loop turns a
		// 200-person room into 40,000 queries.
		$met = array();
		foreach ($present as $userId) {
			$met[$userId] = array_flip(Games_Event::met($hostStream, $userId));
		}

		$groups = array();
		$current = array();
		foreach ($present as $userId) {
			if (count($current) >= $size) {
				$groups[] = $current;
				$current = array();
			}
			// Try to place them where they know nobody. If every open group has
			// someone they've met, put them somewhere anyway — a slightly worse
			// group beats leaving a person standing alone.
			$placed = false;
			foreach ($groups as $i => $group) {
				if (count($group) >= $size) {
					continue;
				}
				$overlap = false;
				foreach ($group as $memberId) {
					if (isset($met[$userId][$memberId])) {
						$overlap = true;
						break;
					}
				}
				if (!$overlap) {
					$groups[$i][] = $userId;
					$placed = true;
					break;
				}
			}
			if (!$placed) {
				$current[] = $userId;
			}
		}
		if ($current) {
			$groups[] = $current;
		}
		return $groups;
	}
}
