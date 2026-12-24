<?php

/**
 * @module Games
 */
class Games_Exception_NoGroup extends Q_Exception
{
	/**
	 * Raised when someone submits on behalf of a group they aren't in.
	 * @class Games_Exception_NoGroup
	 * @constructor
	 * @extends Q_Exception
	 */
};

Q_Exception::add('Games_Exception_NoGroup', "You're not in a group yet — scan someone first.");
