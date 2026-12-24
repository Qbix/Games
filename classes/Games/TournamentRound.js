/**
 * Class representing tournament_round rows.
 *
 * This description should be revised and expanded.
 *
 * @module Games
 */
var Q = require('Q');
var Db = Q.require('Db');
var TournamentRound = Q.require('Base/Games/TournamentRound');

/**
 * Class representing 'TournamentRound' rows in the 'Games' database
 * @namespace Games
 * @class TournamentRound
 * @extends Base.Games.TournamentRound
 * @constructor
 * @param {Object} fields The fields values to initialize table row as
 * an associative array of {column: value} pairs
 */
function Games_TournamentRound (fields) {

	// Run mixed-in constructors
	Games_TournamentRound.constructors.apply(this, arguments);
	
	/*
 	 * Add any privileged methods to the model class here.
	 * Public methods should probably be added further below.
	 */
}

Q.mixin(Games_TournamentRound, TournamentRound);

/*
 * Add any public methods here by assigning them to Games_TournamentRound.prototype
 */

/**
 * The setUp() method is called the first time
 * an object of this class is constructed.
 * @method setUp
 */
Games_TournamentRound.prototype.setUp = function () {
	// put any code here
	// overrides the Base class
};

module.exports = Games_TournamentRound;