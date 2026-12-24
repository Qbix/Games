<?php

/**
 * @module Games
 */
class Games_Exception_NoEditsLeft extends Q_Exception
{
	/**
	 * Raised when a group has used every prompt rewrite it gets.
	 * @class Games_Exception_NoEditsLeft
	 * @constructor
	 * @extends Q_Exception
	 * @param {integer} $allowed
	 */
};

Q_Exception::add('Games_Exception_NoEditsLeft', "No rewrites left — you get {{allowed}}.");
