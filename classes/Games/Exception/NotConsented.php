<?php

/**
 * @module Games
 */
class Games_Exception_NotConsented extends Q_Exception
{
	/**
	 * Raised when someone has not agreed to appear in this particular scene.
	 * @class Games_Exception_NotConsented
	 * @constructor
	 * @extends Q_Exception
	 * @param {string} $name
	 */
};

Q_Exception::add('Games_Exception_NotConsented', "{{name}} hasn't agreed to appear in a scene like that.");
