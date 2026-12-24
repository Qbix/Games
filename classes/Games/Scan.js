/**
 * Class representing scan rows.
 *
 * This description should be revised and expanded.
 *
 * @module Games
 */
var Q = require('Q');
var Db = Q.require('Db');
var Scan = Q.require('Base/Games/Scan');

/**
 * Class representing 'Scan' rows in the 'Games' database
 * <br>who met whom; a venue scan has an empty scannedId and is the proof of presence
 * @namespace Games
 * @class Scan
 * @extends Base.Games.Scan
 * @constructor
 * @param {Object} fields The fields values to initialize table row as
 * an associative array of {column: value} pairs
 */
function Games_Scan (fields) {

	// Run mixed-in constructors
	Games_Scan.constructors.apply(this, arguments);
	
	/*
 	 * Add any privileged methods to the model class here.
	 * Public methods should probably be added further below.
	 */
}

Q.mixin(Games_Scan, Scan);

/*
 * Add any public methods here by assigning them to Games_Scan.prototype
 */

/**
 * The setUp() method is called the first time
 * an object of this class is constructed.
 * @method setUp
 */
Games_Scan.prototype.setUp = function () {
	// put any code here
	// overrides the Base class
};

module.exports = Games_Scan;