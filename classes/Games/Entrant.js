/**
 * Class representing entrant rows.
 *
 * This description should be revised and expanded.
 *
 * @module Games
 */
var Q = require('Q');
var Db = Q.require('Db');
var Entrant = Q.require('Base/Games/Entrant');

/**
 * Class representing 'Entrant' rows in the 'Games' database
 * @namespace Games
 * @class Entrant
 * @extends Base.Games.Entrant
 * @constructor
 * @param {Object} fields The fields values to initialize table row as
 * an associative array of {column: value} pairs
 */
function Games_Entrant (fields) {

	// Run mixed-in constructors
	Games_Entrant.constructors.apply(this, arguments);
	
	/*
 	 * Add any privileged methods to the model class here.
	 * Public methods should probably be added further below.
	 */
}

Q.mixin(Games_Entrant, Entrant);

/*
 * Add any public methods here by assigning them to Games_Entrant.prototype
 */

/**
 * The setUp() method is called the first time
 * an object of this class is constructed.
 * @method setUp
 */
Games_Entrant.prototype.setUp = function () {
	// put any code here
	// overrides the Base class
};

module.exports = Games_Entrant;