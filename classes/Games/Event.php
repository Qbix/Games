<?php
/**
 * @module Games
 */
/**
 * Arrival, check-in, and the scan graph — for whatever stream is hosting.
 *
 * Nothing here checks the host stream's type, on purpose. A Games/event exists
 * as sugar for the case where an app has nothing to hang a game off, but the
 * host is far more often something the app already owns: a Calendars/event, a
 * Communities community, a class, a chat. Point Games at that stream and the
 * people already participating in it are the people in the game.
 *
 * That is what makes this a layer rather than a silo. Requiring apps to create a
 * parallel Games/event alongside the stream they already have would mean two
 * participant lists, two access checks and two places to look for who was there.
 *
 * Two intent scopes, both Users_Intent:
 *
 *   venue  — printed or on a screen at the door, long-lived. Scanning it joins
 *            you to the event stream. This is the proof you were there.
 *   person — phone to phone, short-lived. This is what forms groups and reveals
 *            mutual interests.
 *
 * The difference matters for more than duration. A venue intent is redeemed by
 * many people and must not complete on first use; a person intent is redeemed
 * once and completing it is what tells the originating phone that the scan
 * landed. Users_Intent::complete() is called only for the person scope.
 *
 * @class Games_Event
 * @abstract
 */
abstract class Games_Event
{
	/**
	 * Mint the venue intent for an event. Print this, or put it on a screen.
	 *
	 * Reusable by design: the token identifies the door, not a person, and
	 * everyone who scans redeems the same one. Rotate it by minting a new one,
	 * which is also how you shut the door.
	 *
	 * @method venueIntent
	 * @static
	 * @param {Streams_Stream} $hostStream
	 * @param {integer} [$duration=21600] unused; the lifetime comes from the Users/intents config
	 * @return {Users_Intent}
	 */
	static function venueIntent($hostStream, $duration = 21600)
	{
		// Users_Intent::newIntent($action, $userId, $instructions). How long a code
		// lasts is read from Users/intents/actions/Games/checkin/duration (six hours).
		$intent = Users_Intent::newIntent('Games/checkin', null, array(
			'publisherId' => $hostStream->publisherId,
			'streamName' => $hostStream->name,
			'scope' => 'venue'
		));

		$hostStream->setAttribute('venueToken', $intent->token);
		$hostStream->changed($hostStream->publisherId);
		return $intent;
	}

	/**
	 * Mint a person intent — the code on your own screen for someone else to scan.
	 *
	 * Short by default. A long-lived personal code can be screenshotted and
	 * passed around, and the whole value of a person scan is that it's evidence
	 * two people stood next to each other.
	 *
	 * @method personIntent
	 * @static
	 * @param {Streams_Stream} $hostStream
	 * @param {string} $userId
	 * @param {integer} [$duration=300] unused; the lifetime comes from the Users/intents config
	 * @return {Users_Intent}
	 */
	static function personIntent($hostStream, $userId, $duration = 300)
	{
		$intent = Users_Intent::newIntent('Games/scan', $userId, array(
			'publisherId' => $hostStream->publisherId,
			'streamName' => $hostStream->name,
			'scope' => 'person',
			'userId' => $userId
		));
		return $intent;
	}

	/**
	 * Join a user to an event and record the arrival.
	 *
	 * Idempotent — someone who scans the door twice is not two arrivals, and the
	 * scan row's primary key enforces that rather than a check that races.
	 *
	 * The join is the part an app may not want. On an event that is a booking, a
	 * stranger at the door should leave an arrival, not a place at the table. The
	 * app hooks the event Games/checkin/join (under Q/handlersAfterEvent) and sets
	 * its second argument, $result, to false to skip the join. The arrival is
	 * recorded either way. Calendars does this for anyone who has not booked.
	 *
	 * @method checkin
	 * @static
	 * @param {Streams_Stream} $hostStream
	 * @param {string} $userId
	 * @return {boolean} whether this was a first arrival
	 */
	static function checkin($hostStream, $userId)
	{
		$publisherId = $hostStream->publisherId;
		$hostStreamName = $hostStream->name;

		$scan = new Games_Scan();
		$scan->publisherId = $publisherId;
		$scan->hostStreamName = $hostStreamName;
		$scan->scannerId = $userId;
		$scan->scannedId = '';
		$first = !$scan->retrieve();

		$scan->scope = 'venue';
		$scan->save(true);

		$join = true;
		Q::event('Games/checkin/join', array(
			'hostStream' => $hostStream,
			'userId' => $userId
		), true, false, $join);
		if ($join !== false) {
			$hostStream->join(array('userId' => $userId, 'subscribed' => true));
		}

		if ($first) {
			$hostStream->post($userId, array(
				'type' => 'Games/event/arrived',
				'content' => '',
				'instructions' => Q::json_encode(array('userId' => $userId))
			), true);
		}
		return $first;
	}

	/**
	 * Record a person-to-person scan and return what the two have in common.
	 *
	 * Stored once per ordered pair. A scans B and B scans A are two rows, which
	 * is deliberate: interest bingo and find-the-connector both care who
	 * initiated, and collapsing the direction loses that for no saving.
	 *
	 * @method scan
	 * @static
	 * @param {Streams_Stream} $hostStream
	 * @param {string} $scannerId
	 * @param {string} $scannedId
	 * @param {string} [$roundStreamName='']
	 * @return {array} array('first' => bool, 'shared' => array of interest titles)
	 */
	static function scan($hostStream, $scannerId, $scannedId, $roundStreamName = '')
	{
		if ($scannerId === $scannedId) {
			throw new Q_Exception_BadValue(array(
				'internal' => 'scannedId',
				'problem' => 'you cannot scan yourself'
			));
		}
		$shared = self::sharedInterests($hostStream, $scannerId, $scannedId);

		$scan = new Games_Scan();
		$scan->publisherId = $hostStream->publisherId;
		$scan->hostStreamName = $hostStream->name;
		$scan->scannerId = $scannerId;
		$scan->scannedId = $scannedId;
		$first = !$scan->retrieve();
		$scan->scope = 'person';
		$scan->roundStreamName = $roundStreamName;
		// Snapshot: what they had in common at the moment they met. Interests
		// change, and "you both liked X" should stay true about that evening.
		$scan->sharedInterests = Q::json_encode(array_values($shared));
		$scan->save(true);

		// Meeting someone should leave you with a way to reach them afterwards.
		// The deck's whole premise is "solid reasons to stay in touch", and a
		// scan that produces only a game score does not deliver that.
		if ($first and Q_Config::get('Games', 'scan', 'addContacts', true)) {
			self::connect($scannerId, $scannedId, $hostStream);
		}

		return compact('first', 'shared');
	}

	/**
	 * Add two people to each other's contacts under a label for this host.
	 *
	 * Both directions, because a one-way contact is an address book entry and a
	 * two-way one is an introduction. Failures are logged, not thrown — losing a
	 * contact is a smaller harm than a scan that appears to fail in front of the
	 * person you just met.
	 *
	 * @method connect
	 * @static
	 * @param {string} $userIdA
	 * @param {string} $userIdB
	 * @param {Streams_Stream} [$hostStream] labels the contact with the occasion
	 * @return {boolean}
	 */
	static function connect($userIdA, $userIdB, $hostStream = null)
	{
		if (!class_exists('Users_Contact', true)) {
			return false;
		}
		$label = Q_Config::get('Games', 'scan', 'contactLabel', 'Games/met');
		$nickname = $hostStream ? substr((string)$hostStream->title, 0, 255) : '';
		try {
			Users_Contact::addContact(
				$userIdA, $label, $userIdB, $nickname, $userIdA, true, true
			);
			Users_Contact::addContact(
				$userIdB, $label, $userIdA, $nickname, $userIdB, true, true
			);
		} catch (Exception $e) {
			Q::log('Games: could not add contacts for '
				. "$userIdA/$userIdB: " . $e->getMessage());
			return false;
		}
		return true;
	}

	/**
	 * The interest streams an event exposes — the branded tap grid.
	 * A category stream per event holding the organizer's chosen interests,
	 * rather than the global interest set, which is too broad to tap through.
	 * @method interests
	 * @static
	 * @param {Streams_Stream} $hostStream
	 * @return {array} normalized title => title
	 */
	static function interests($hostStream)
	{
		$categoryName = $hostStream->name . '/interests';
		list($relations, $streams) = Streams::related(
			null, $hostStream->publisherId, $categoryName, true,
			array('type' => 'Streams/interests', 'limit' => 100, 'skipAccess' => true)
		);
		$interests = array();
		foreach ($streams as $stream) {
			$interests[Q_Utils::normalize($stream->title)] = $stream->title;
		}
		// Relations with the same weight come back in no fixed order, and a bingo card is dealt
		// from this list, so the same event must always give the same order.
		ksort($interests);
		return $interests;
	}

	/**
	 * Which of the event's interests two users both selected.
	 * @method sharedInterests
	 * @static
	 * @return {array}
	 */
	static function sharedInterests($hostStream, $userIdA, $userIdB)
	{
		$a = self::interestsOf($hostStream, $userIdA);
		$b = self::interestsOf($hostStream, $userIdB);
		return array_intersect_key($a, $b);
	}

	/**
	 * One user's selections from this event's interest set.
	 * @method interestsOf
	 * @static
	 * @return {array} normalized title => title
	 */
	static function interestsOf($hostStream, $userId)
	{
		$categoryName = $hostStream->name . '/interests';
		$rows = Streams_Participant::select('streamName')->where(array(
			'publisherId' => $hostStream->publisherId,
			'userId' => $userId,
			'state' => 'participating',
			'streamName' => new Db_Range($categoryName . '/', true, false, $categoryName . '0')
		))->fetchAll(PDO::FETCH_COLUMN, 0);

		$all = self::interests($hostStream);
		$selected = array();
		foreach ($rows as $streamName) {
			$key = substr($streamName, strlen($categoryName) + 1);
			if (isset($all[$key])) {
				$selected[$key] = $all[$key];
			}
		}
		return $selected;
	}

	/**
	 * Everyone this user has scanned, or been scanned by, at this event.
	 * The adjacency list for find-the-connector and for "who haven't you met".
	 * @method met
	 * @static
	 * @return {array} userIds
	 */
	static function met($hostStream, $userId)
	{
		$publisherId = $hostStream->publisherId;
		$hostStreamName = $hostStream->name;

		$out = Games_Scan::select('scannedId')->where(array(
			'publisherId' => $publisherId,
			'hostStreamName' => $hostStreamName,
			'scannerId' => $userId,
			'scope' => 'person'
		))->fetchAll(PDO::FETCH_COLUMN, 0);

		$in = Games_Scan::select('scannerId')->where(array(
			'publisherId' => $publisherId,
			'hostStreamName' => $hostStreamName,
			'scannedId' => $userId,
			'scope' => 'person'
		))->fetchAll(PDO::FETCH_COLUMN, 0);

		return array_values(array_unique(array_merge($out, $in)));
	}

	/**
	 * The Metrics tracker for an event, so printed links and QR codes attribute.
	 * @method tracker
	 * @static
	 * @param {Streams_Stream} $hostStream
	 * @param {integer} [$sentCount=0]
	 * @return {Metrics_Tracker}
	 */
	static function tracker($hostStream, $sentCount = 0)
	{
		$id = $hostStream->publisherId . '/' . Q_Utils::normalize($hostStream->name);
		$tracker = new Metrics_Tracker();
		$tracker->id = substr($id, 0, 63); // the column is varbinary(63) and truncates silently
		if (!$tracker->retrieve()) {
			$tracker->publisherId = $hostStream->publisherId;
			$tracker->sentCount = $sentCount;
			$tracker->visitsCount = 0;
			$tracker->save();
		}
		return $tracker;
	}
}
