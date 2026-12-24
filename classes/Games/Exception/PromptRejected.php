<?php

/**
 * @module Games
 */
class Games_Exception_PromptRejected extends Q_Exception
{
	/**
	 * Raised when a proposed scene does not pass moderation.
	 * @class Games_Exception_PromptRejected
	 * @constructor
	 * @extends Q_Exception
	 * @param {string} $reason
	 * @param {integer} $remaining
	 */
};

Q_Exception::add('Games_Exception_PromptRejected', "{{reason}} ({{remaining}} rewrites left)");
