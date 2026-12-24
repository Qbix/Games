<?php

/**
 * @module Games
 */
class Games_Exception_StaleMove extends Q_Exception
{
	/**
	 * Raised when the client's moveCount does not match the stored one. The client
	 * should refresh and retry against the position it now sees.
	 * @class Games_Exception_StaleMove
	 * @constructor
	 * @extends Q_Exception
	 * @param {integer} $expected
	 * @param {integer} $received
	 */
};

Q_Exception::add('Games_Exception_StaleMove', 'The game has moved on. Expected move {{expected}}, got {{received}}.');
