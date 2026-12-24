/**
 * Class representing pledge rows.
 *
 * This description should be revised and expanded.
 *
 * @module Games
 */
var Q = require('Q');
var Db = Q.require('Db');
var Pledge = Q.require('Base/Games/Pledge');

/**
 * Class representing 'Pledge' rows in the 'Games' database
 * <br>pledges are credits by default; imported from a ContestContract when one is linked
 * @namespace Games
 * @class Pledge
 * @extends Base.Games.Pledge
 * @constructor
 * @param {Object} fields The fields values to initialize table row as
 * an associative array of {column: value} pairs
 */
function Games_Pledge (fields) {

	// Run mixed-in constructors
	Games_Pledge.constructors.apply(this, arguments);
	
	/*
 	 * Add any privileged methods to the model class here.
	 * Public methods should probably be added further below.
	 */
}

Q.mixin(Games_Pledge, Pledge);

/*
 * Add any public methods here by assigning them to Games_Pledge.prototype
 */

/**
 * The setUp() method is called the first time
 * an object of this class is constructed.
 * @method setUp
 */
Games_Pledge.prototype.setUp = function () {
	// put any code here
	// overrides the Base class
};

module.exports = Games_Pledge;