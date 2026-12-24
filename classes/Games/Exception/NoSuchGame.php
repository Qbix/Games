<?php

/**
 * @module Games
 */
class Games_Exception_NoSuchGame extends Q_Exception
{
	/**
	 * Raised when a gameId has no engine registered under Games/games config.
	 * @class Games_Exception_NoSuchGame
	 * @constructor
	 * @extends Q_Exception
	 * @param {string} $gameId
	 */
};

Q_Exception::add('Games_Exception_NoSuchGame', 'There is no game registered as {{gameId}}.');
