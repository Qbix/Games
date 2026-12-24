<?php

/**
 * @module Games
 */
class Games_Exception_ExpiredCode extends Q_Exception
{
	/**
	 * Raised when a scanned intent token has expired or was already used.
	 * @class Games_Exception_ExpiredCode
	 * @constructor
	 * @extends Q_Exception
	 */
};

Q_Exception::add('Games_Exception_ExpiredCode', 'That code has expired.');
