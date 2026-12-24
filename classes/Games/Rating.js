/**
 * Class representing rating rows.
 *
 * This description should be revised and expanded.
 *
 * @module Games
 */
var Q = require('Q');
var Db = Q.require('Db');
var Rating = Q.require('Base/Games/Rating');

/**
 * Class representing 'Rating' rows in the 'Games' database
 * <br>per-game skill rating, used for team balancing
 * @namespace Games
 * @class Rating
 * @extends Base.Games.Rating
 * @constructor
 * @param {Object} fields The fields values to initialize table row as
 * an associative array of {column: value} pairs
 */
function Games_Rating (fields) {

	// Run mixed-in constructors
	Games_Rating.constructors.apply(this, arguments);
	
	/*
 	 * Add any privileged methods to the model class here.
	 * Public methods should probably be added further below.
	 */
}

Q.mixin(Games_Rating, Rating);

/*
 * Add any public methods here by assigning them to Games_Rating.prototype
 */

/**
 * The setUp() method is called the first time
 * an object of this class is constructed.
 * @method setUp
 */
Games_Rating.prototype.setUp = function () {
	// put any code here
	// overrides the Base class
};

module.exports = Games_Rating;