<?php

/**
 * @module Games
 */
class Games_Exception_NotCheckedIn extends Q_Exception
{
	/**
	 * Raised when someone acts on an event they haven't arrived at.
	 * @class Games_Exception_NotCheckedIn
	 * @constructor
	 * @extends Q_Exception
	 */
};

Q_Exception::add('Games_Exception_NotCheckedIn', 'Scan the code at the door first.');
