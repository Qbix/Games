<?php
/**
 * Games plugin
 * @module Games
 */
/**
 * Static methods for the Games plugin.
 * @class Games
 * @abstract
 */
abstract class Games
{
	/**
	 * The access levels a stream of this type gets when it is created.
	 *
	 * Streams reads the "defaults" of the exact type only, and Games names its
	 * streams Games/round/{gameId}, Games/game/{gameId} and Games/tournament/{gameId},
	 * which no config block describes. Without this, every one of them is created
	 * with read, write and admin levels of 0 and nobody but the publisher can see it.
	 * @method levels
	 * @static
	 * @param {string} $baseType One of Games/round, Games/game, Games/tournament
	 * @return {array} readLevel, writeLevel and adminLevel for Streams::create fields
	 */
	static function levels($baseType)
	{
		$defaults = Q_Config::get('Streams', 'types', $baseType, 'defaults', array());
		return array_intersect_key(
			$defaults, array_flip(array('readLevel', 'writeLevel', 'adminLevel'))
		);
	}

	/**
	 * The URL of one of the plugin's pages. Q_Uri::url wants a URI (module, action and the route's
	 * fields), not a path, so this names the action and the fields the route takes.
	 * @method url
	 * @static
	 * @param {string} $action For example round, event, standings, tournament, screen, lobby
	 * @param {array} [$fields=array()] The fields the route has, such as publisherId and roundId
	 * @return {string}
	 */
	static function url($action, array $fields = array())
	{
		return Q_Uri::url(array_merge(array('module' => 'Games', 'action' => $action), $fields));
	}

	/**
	 * One line of the plugin's text, from text/Games/content in the viewer's language.
	 * The views print it as HTML, so it is escaped here; use textPlain for a title or anything else
	 * that is not markup.
	 * @method text
	 * @static
	 * @param {array|string} $keys The path into the text file, such as array('round', 'Projector')
	 * @param {string} [$default=''] What to print when the text file has no such line
	 * @return {string}
	 */
	static function text($keys, $default = '')
	{
		return Q_Html::text(self::textPlain($keys, $default));
	}

	/**
	 * The same line, not escaped.
	 * @method textPlain
	 * @static
	 * @param {array|string} $keys
	 * @param {string} [$default='']
	 * @return {string}
	 */
	static function textPlain($keys, $default = '')
	{
		$text = Q_Text::get('Games/content', array('dontThrow' => true));
		foreach ((array)$keys as $key) {
			if (!is_array($text) or !isset($text[$key])) {
				return $default;
			}
			$text = $text[$key];
		}
		return is_string($text) ? $text : $default;
	}

	/**
	 * Extract the gameId from a stream type or name.
	 * "Games/game/chess" and "Games/game/chess/abc123" both give "chess".
	 * @method gameId
	 * @static
	 * @param {string} $typeOrName
	 * @return {string}
	 */
	static function gameId($typeOrName)
	{
		$parts = explode('/', $typeOrName);
		if (count($parts) < 3 or $parts[0] !== 'Games' or $parts[1] !== 'game') {
			throw new Q_Exception_BadValue(array(
				'internal' => 'stream type',
				'problem' => "$typeOrName is not a Games/game/{gameId} type"
			));
		}
		return $parts[2];
	}

	/**
	 * Instantiate the engine registered for a gameId.
	 * Sub-plugins register by merging into Games/games/{gameId}/engine config.
	 * @method engine
	 * @static
	 * @param {string} $gameId
	 * @return {Games_Engine}
	 */
	static function engine($gameId)
	{
		static $cache = array();
		if (isset($cache[$gameId])) {
			return $cache[$gameId];
		}
		$className = Q_Config::expect('Games', 'games', $gameId, 'engine');
		if (!class_exists($className, true)) {
			throw new Q_Exception_MissingClass(array('className' => $className));
		}
		$engine = new $className($gameId);
		if (!($engine instanceof Games_Engine)) {
			throw new Q_Exception_BadValue(array(
				'internal' => "Games/games/$gameId/engine",
				'problem' => "$className must extend Games_Engine"
			));
		}
		return $cache[$gameId] = $engine;
	}

	/**
	 * Read one player's private state.
	 * The only place games_player_state is ever read. Callers must have already
	 * established that $userId is the requesting user.
	 * @method playerState
	 * @static
	 * @return {array} array('content' => array, 'version' => int)
	 */
	static function playerState($publisherId, $streamName, $userId)
	{
		$row = new Games_PlayerState();
		$row->publisherId = $publisherId;
		$row->streamName = $streamName;
		$row->userId = $userId;
		if (!$row->retrieve()) {
			return array('content' => array(), 'version' => 0);
		}
		return array(
			'content' => Q::json_decode($row->content, true),
			'version' => (int)$row->version
		);
	}

	/**
	 * Write one player's private state and push it to their devices.
	 *
	 * The socket push is best effort. Users_Socket::emitToUser returns false
	 * when the player has no clients online and queues nothing, so the client
	 * must also fetch Games/playerState on connect and after any reconnect. The row is
	 * the source of truth; the push only saves a round trip.
	 *
	 * @method setPlayerState
	 * @static
	 * @param {string} $publisherId
	 * @param {string} $streamName
	 * @param {string} $userId
	 * @param {array} $content
	 * @param {string} $gameId
	 * @param {boolean} [$push=true]
	 * @return {integer} the new version
	 */
	static function setPlayerState($publisherId, $streamName, $userId, $content, $gameId, $push = true)
	{
		$row = new Games_PlayerState();
		$row->publisherId = $publisherId;
		$row->streamName = $streamName;
		$row->userId = $userId;
		$version = $row->retrieve() ? ((int)$row->version + 1) : 1;
		$row->gameId = $gameId;
		$row->content = Q::json_encode($content);
		$row->version = $version;
		$row->save(true);

		if ($push) {
			Q_Utils::sendToNode(array(
				'Q/method' => 'Users/emitToUser',
				'userId' => $userId,
				'event' => 'Games/playerState',
				'data' => compact('publisherId', 'streamName', 'content', 'version')
			));
		}
		return $version;
	}

	/**
	 * Read the hidden shared state (undealt deck, solution, hidden roles).
	 * @method secret
	 * @static
	 * @return {array}
	 */
	static function secret($publisherId, $streamName)
	{
		$row = new Games_Secret();
		$row->publisherId = $publisherId;
		$row->streamName = $streamName;
		return $row->retrieve()
			? Q::json_decode($row->content, true)
			: array();
	}

	/**
	 * @method setSecret
	 * @static
	 */
	static function setSecret($publisherId, $streamName, $content, $gameId)
	{
		$row = new Games_Secret();
		$row->publisherId = $publisherId;
		$row->streamName = $streamName;
		$row->gameId = $gameId;
		$row->content = Q::json_encode($content);
		$row->save(true);
		return $row;
	}

	/**
	 * Deterministic Fisher-Yates using a seed, so a shuffle can be verified
	 * after the fact. Commit the hash at game start, reveal the seed at game end,
	 * and any player can replay the shuffle and confirm nobody stacked the deck.
	 * @method shuffle
	 * @static
	 * @param {array} $items
	 * @param {string} $seed hex string
	 * @return {array} the shuffled copy
	 */
	static function shuffle(array $items, $seed)
	{
		$n = count($items);
		$stream = '';
		$counter = 0;
		for ($i = $n - 1; $i > 0; --$i) {
			// draw 4 bytes of keystream at a time
			if (strlen($stream) < 4) {
				$stream .= hash('sha256', $seed . ':' . $counter++, true);
			}
			$word = unpack('N', substr($stream, 0, 4))[1];
			$stream = substr($stream, 4);
			$j = $word % ($i + 1);
			$tmp = $items[$i];
			$items[$i] = $items[$j];
			$items[$j] = $tmp;
		}
		return $items;
	}

	/**
	 * @method newSeed
	 * @static
	 * @return {array} array($seed, $commitHash)
	 */
	static function newSeed()
	{
		$seed = bin2hex(random_bytes(32));
		return array($seed, hash('sha256', $seed));
	}

	/**
	 * Which team a participant is on. Lives in Streams_Participant.extra,
	 * which clients cannot write (Streams_participant_post is a no-op stub)
	 * but every participant can read. Correct for teams; never use it for cards.
	 * @method team
	 * @static
	 * @param {Streams_Participant} $participant
	 * @return {string}
	 */
	static function team($participant)
	{
		return $participant ? $participant->getExtra('Games/team', '') : '';
	}

	/**
	 * Split userIds into $count teams with the smallest rating gap this
	 * greedy pass can find: sort by rating descending, then repeatedly assign
	 * the next player to whichever team is currently weakest.
	 * @method balance
	 * @static
	 * @param {array} $userIds
	 * @param {string} $gameId
	 * @param {integer} [$count=2]
	 * @return {array} teamId => array of userIds
	 */
	static function balance(array $userIds, $gameId, $count = 2)
	{
		$default = Q_Config::get('Games', 'balance', 'defaultRating', 1500);
		$fetched = array();
		if ($userIds) {
			$rows = Games_Rating::select('*')->where(array(
				'userId' => $userIds,
				'gameId' => $gameId
			))->fetchDbRows();
			foreach ($rows as $row) {
				$fetched[$row->userId] = (float)$row->rating;
			}
		}
		// Built from $userIds, not from what came back, so the result depends on
		// who was asked for rather than on what the query happened to return.
		$ratings = array();
		foreach ($userIds as $userId) {
			$ratings[$userId] = isset($fetched[$userId])
				? $fetched[$userId]
				: (float)$default;
		}
		arsort($ratings);

		$teams = array();
		$totals = array();
		for ($i = 1; $i <= $count; ++$i) {
			$teams["team$i"] = array();
			$totals["team$i"] = 0.0;
		}
		foreach ($ratings as $userId => $rating) {
			asort($totals);
			$weakest = key($totals);
			$teams[$weakest][] = $userId;
			$totals[$weakest] += $rating;
		}
		return $teams;
	}
}
