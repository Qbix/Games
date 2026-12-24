/**
 * Class representing pairing rows.
 *
 * This description should be revised and expanded.
 *
 * @module Games
 */
var Q = require('Q');
var Db = Q.require('Db');
var Pairing = Q.require('Base/Games/Pairing');

/**
 * Class representing 'Pairing' rows in the 'Games' database
 * @namespace Games
 * @class Pairing
 * @extends Base.Games.Pairing
 * @constructor
 * @param {Object} fields The fields values to initialize table row as
 * an associative array of {column: value} pairs
 */
function Games_Pairing (fields) {

	// Run mixed-in constructors
	Games_Pairing.constructors.apply(this, arguments);
	
	/*
 	 * Add any privileged methods to the model class here.
	 * Public methods should probably be added further below.
	 */
}

Q.mixin(Games_Pairing, Pairing);

/*
 * Add any public methods here by assigning them to Games_Pairing.prototype
 */

/**
 * The setUp() method is called the first time
 * an object of this class is constructed.
 * @method setUp
 */
Games_Pairing.prototype.setUp = function () {
	// put any code here
	// overrides the Base class
};

module.exports = Games_Pairing;