/**
 * Class representing submission rows.
 *
 * This description should be revised and expanded.
 *
 * @module Games
 */
var Q = require('Q');
var Db = Q.require('Db');
var Submission = Q.require('Base/Games/Submission');

/**
 * Class representing 'Submission' rows in the 'Games' database
 * @namespace Games
 * @class Submission
 * @extends Base.Games.Submission
 * @constructor
 * @param {Object} fields The fields values to initialize table row as
 * an associative array of {column: value} pairs
 */
function Games_Submission (fields) {

	// Run mixed-in constructors
	Games_Submission.constructors.apply(this, arguments);
	
	/*
 	 * Add any privileged methods to the model class here.
	 * Public methods should probably be added further below.
	 */
}

Q.mixin(Games_Submission, Submission);

/*
 * Add any public methods here by assigning them to Games_Submission.prototype
 */

/**
 * The setUp() method is called the first time
 * an object of this class is constructed.
 * @method setUp
 */
Games_Submission.prototype.setUp = function () {
	// put any code here
	// overrides the Base class
};

module.exports = Games_Submission;