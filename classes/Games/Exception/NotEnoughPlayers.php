<?php

/**
 * @module Games
 */
class Games_Exception_NotEnoughPlayers extends Q_Exception
{
	/**
	 * Raised when a game is started with fewer players than its config allows.
	 * @class Games_Exception_NotEnoughPlayers
	 * @constructor
	 * @extends Q_Exception
	 * @param {integer} $min
	 * @param {integer} $count
	 */
};

Q_Exception::add('Games_Exception_NotEnoughPlayers', 'This game needs at least {{min}} players, and has {{count}}.');
