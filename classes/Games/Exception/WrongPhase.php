<?php

/**
 * @module Games
 */
class Games_Exception_WrongPhase extends Q_Exception
{
	/**
	 * Raised when an action does not apply in the game's current phase.
	 * @class Games_Exception_WrongPhase
	 * @constructor
	 * @extends Q_Exception
	 * @param {string} $phase
	 */
};

Q_Exception::add('Games_Exception_WrongPhase', 'Cannot do that while the game is {{phase}}.');
