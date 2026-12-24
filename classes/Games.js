/**
 * Games model
 * @module Games
 * @main Games
 */
var Q = require('Q');

/**
 * Static methods for the Games model
 * @class Games
 * @extends Base.Games
 * @static
 */
function Games() { };
module.exports = Games;

var Base_Games = Q.require('Base/Games');
Q.mixin(Games, Base_Games);

/*
 * This is where you would place all the static methods for the models,
 * the ones that don't strongly pertain to a particular row or table.
 * Just assign them as methods of the Games object.
 * If file 'Games.js.inc' exists, its content is included
 * * * */

/* * * */