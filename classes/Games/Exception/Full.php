<?php

/**
 * @module Games
 */
class Games_Exception_Full extends Q_Exception
{
	/**
	 * Raised when someone tries to join a game that already has its maximum players.
	 * @class Games_Exception_Full
	 * @constructor
	 * @extends Q_Exception
	 */
};

Q_Exception::add('Games_Exception_Full', 'This game is full.');
