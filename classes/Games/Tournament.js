/**
 * Class representing tournament rows.
 *
 * This description should be revised and expanded.
 *
 * @module Games
 */
var Q = require('Q');
var Db = Q.require('Db');
var Tournament = Q.require('Base/Games/Tournament');

/**
 * Class representing 'Tournament' rows in the 'Games' database
 * @namespace Games
 * @class Tournament
 * @extends Base.Games.Tournament
 * @constructor
 * @param {Object} fields The fields values to initialize table row as
 * an associative array of {column: value} pairs
 */
function Games_Tournament (fields) {

	// Run mixed-in constructors
	Games_Tournament.constructors.apply(this, arguments);
	
	/*
 	 * Add any privileged methods to the model class here.
	 * Public methods should probably be added further below.
	 */
}

Q.mixin(Games_Tournament, Tournament);

/*
 * Add any public methods here by assigning them to Games_Tournament.prototype
 */

/**
 * The setUp() method is called the first time
 * an object of this class is constructed.
 * @method setUp
 */
Games_Tournament.prototype.setUp = function () {
	// put any code here
	// overrides the Base class
};

module.exports = Games_Tournament;