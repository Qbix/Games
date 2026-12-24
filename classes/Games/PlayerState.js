/**
 * Class representing player_state rows.
 *
 * This description should be revised and expanded.
 *
 * @module Games
 */
var Q = require('Q');
var Db = Q.require('Db');
var PlayerState = Q.require('Base/Games/PlayerState');

/**
 * Class representing 'PlayerState' rows in the 'Games' database
 * <br>private per-player state
 * @namespace Games
 * @class PlayerState
 * @extends Base.Games.PlayerState
 * @constructor
 * @param {Object} fields The fields values to initialize table row as
 * an associative array of {column: value} pairs
 */
function Games_PlayerState (fields) {

	// Run mixed-in constructors
	Games_PlayerState.constructors.apply(this, arguments);
	
	/*
 	 * Add any privileged methods to the model class here.
	 * Public methods should probably be added further below.
	 */
}

Q.mixin(Games_PlayerState, PlayerState);

/*
 * Add any public methods here by assigning them to Games_PlayerState.prototype
 */

/**
 * The setUp() method is called the first time
 * an object of this class is constructed.
 * @method setUp
 */
Games_PlayerState.prototype.setUp = function () {
	// put any code here
	// overrides the Base class
};

module.exports = Games_PlayerState;