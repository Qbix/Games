<?php

/**
 * Loads the plugin's client script on every page, which registers the Games/* tools.
 * Without this the tools are never defined and Q.Tool.define for them never runs.
 */
function Games_before_Q_responseExtras()
{
	Q_Response::addScript('{{Games}}/js/Games.js', 'Games');
}
