<?php

/**
 * The tables of a table game, as the lobby lists them.
 *
 * @class Games_Lobby
 */
class Games_Lobby
{
	/**
	 * Games a lobby can open a table for. A round game is played at an event,
	 * from its host's page, so it has no tables.
	 *
	 * @method tableGames
	 * @static
	 * @return {array} gameId => config
	 */
	static function tableGames()
	{
		$result = array();
		foreach (Q_Config::get('Games', 'games', array()) as $gameId => $config) {
			if (is_array($config) and Q::ifset($config, 'kind', 'match') === 'match') {
				$result[$gameId] = $config;
			}
		}
		return $result;
	}

	/**
	 * The open tables of one game, newest first.
	 *
	 * @method tables
	 * @static
	 * @param {string} $communityId the lobby's publisher
	 * @param {string} $gameId
	 * @param {string} $userId the viewer, or ''
	 * @return {array}
	 */
	static function tables($communityId, $gameId, $userId)
	{
		$lobbyName = "Games/lobby/$gameId";
		$lobby = Streams::fetchOne($userId, $communityId, $lobbyName);
		if (!$lobby) {
			return array();
		}
		// A table is published by whoever opened it, not by the community that owns the lobby, so the
		// related streams are fetched under their own publishers rather than the lobby's.
		$relations = Streams::related(
			$userId, $communityId, $lobbyName, true,
			array('type' => 'Games/game', 'limit' => 50, 'ascending' => false, 'relationsOnly' => true)
		);
		$byPublisher = array();
		foreach ($relations as $relation) {
			$byPublisher[$relation->fromPublisherId][] = $relation->fromStreamName;
		}
		$open = array();
		foreach ($byPublisher as $publisherId => $names) {
			foreach (Streams::fetch($userId, $publisherId, $names) as $name => $s) {
				if ($s and $s->testReadLevel('see') and $s->getAttribute('phase') === 'waiting') {
					$open[$name] = $s;
				}
			}
		}
		if (!$open) {
			return array();
		}
		$counts = array();
		foreach ($open as $name => $s) {
			$counts[$name] = count(Streams_Participant::getUserIds($s->publisherId, $name, 'participating'));
		}
		$tables = array();
		foreach ($open as $name => $s) {
			$host = $s->getAttribute('host');
			$tables[] = array(
				'publisherId' => $s->publisherId,
				'streamName' => $name,
				'title' => $s->title ?: 'Table',
				'host' => $host ? Streams::displayName($host, array('short' => true, 'html' => false)) : '',
				'players' => (int)Q::ifset($counts, $name, 0),
				'url' => Games::url('game', array('gameId' => $gameId, 'publisherId' => $s->publisherId, 'gameStreamId' => Games_Round::idOf($name)))
			);
		}
		return $tables;
	}
}
