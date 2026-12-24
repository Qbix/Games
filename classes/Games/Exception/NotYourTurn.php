<?php

/**
 * @module Games
 */
class Games_Exception_NotYourTurn extends Q_Exception
{
	/**
	 * Raised when a participant tries to move out of turn.
	 * @class Games_Exception_NotYourTurn
	 * @constructor
	 * @extends Q_Exception
	 * @param {string} $turn
	 */
};

Q_Exception::add('Games_Exception_NotYourTurn', 'It is not your turn.');
