<?php

/**
 * @module Games
 */
class Games_Exception_BadSubmission extends Q_Exception
{
	/**
	 * Raised when a game's validate() rejects a submission.
	 * @class Games_Exception_BadSubmission
	 * @constructor
	 * @extends Q_Exception
	 * @param {string} $reason
	 */
};

Q_Exception::add('Games_Exception_BadSubmission', "That doesn't work: {{reason}}");
