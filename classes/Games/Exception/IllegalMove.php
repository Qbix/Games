<?php

/**
 * @module Games
 */
class Games_Exception_IllegalMove extends Q_Exception
{
	/**
	 * Raised when an engine rejects a move as not legal in the current position.
	 * @class Games_Exception_IllegalMove
	 * @constructor
	 * @extends Q_Exception
	 * @param {string} $reason
	 */
};

Q_Exception::add('Games_Exception_IllegalMove', 'That move is not legal: {{reason}}');
