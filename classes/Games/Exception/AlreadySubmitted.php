<?php

/**
 * @module Games
 */
class Games_Exception_AlreadySubmitted extends Q_Exception
{
	/**
	 * Raised when an entrant submits twice to a game that allows one entry.
	 * @class Games_Exception_AlreadySubmitted
	 * @constructor
	 * @extends Q_Exception
	 */
};

Q_Exception::add('Games_Exception_AlreadySubmitted', 'You have already submitted to this round.');
