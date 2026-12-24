/**
 * The streaming half of the photo pipeline.
 *
 * PHP does the cutouts and the GD composite, then stops and leaves the task at
 * stage 'harmonize' or 'diffusion'. This finishes it. The reason it exists as a
 * separate worker is narrow: the last pass is the one that can emit intermediate
 * frames, and PHP holding open an eight-second SSE connection to OpenAI while a
 * party waits is the thing the whole pipeline is arranged to avoid.
 *
 * SSE is the upstream leg only — it is how OpenAI streams, not a choice. Frames
 * reach phones over the ordinary Qbix socket, via Users.Socket.emitToUser.
 *
 * Requires the AI plugin's partial-image support (AI_Image.supportsPartials).
 * Without it this still works — the adapter simply never calls onPartial, no
 * frames go out, and the client animates blind until the final image lands.
 * That is also exactly what happens with Google's nanobanana path, which returns
 * one finished image and nothing before it.
 *
 * Partial frames go straight to the phone over its socket, not through Streams:
 * a base64 partial is 100KB and up, and streams_message.instructions is
 * varchar(8191). Progress on the task stream stays as attributes, which is what
 * everyone else in the room is watching.
 *
 *   node scripts/Games/render.js
 *
 * @module Games
 */

var fs = require('fs');

require('../Q.inc')(function (Q) {

	var Streams = Q.plugins.Streams;
	var Users = Q.plugins.Users;
	var AI_Image = require('AI/Image');

	var config = Q.Config.get(['Games', 'photo'], {}) || {};
	var adapterName = config.adapter || 'openai';
	var partials = Math.max(1, Math.min(3, parseInt(config.partialImages || 3, 10)));
	var pollMs = parseInt(config.nodePollMs || 2000, 10);
	var size = config.compositeSize || '1024x1024';
	var timeout = parseInt(config.timeout || 120, 10);

	var ai = AI_Image.create(adapterName);
	if (!ai) {
		console.error('Games/render.js: no such AI image adapter: ' + adapterName);
		return;
	}
	var streams = typeof ai.supportsPartials === 'function' && ai.supportsPartials();
	console.log('Games/render.js: adapter ' + adapterName
		+ (streams ? ' streams ' + partials + ' partial frames'
		           : ' has no partial frames; clients will animate blind'));

	/**
	 * Find a task PHP has staged for us.
	 * Claimed by flipping `stage` and re-reading, same as the PHP side.
	 */
	function nextTask(callback) {
		Streams.RelatedTo.SELECT('*').where({
			type: 'Games/renders'
		}).orderBy('weight', true).limit(50).execute(function (err, rows) {
			if (err || !rows || !rows.length) { return callback(err, null); }
			var i = 0;
			(function tryNext() {
				if (i >= rows.length) { return callback(null, null); }
				var row = rows[i++];
				Streams.Stream.fetch(null, row.fromPublisherId, row.fromStreamName,
				function (err, task) {
					if (err || !task) { return tryNext(); }
					var stage = task.getAttribute('stage');
					if (stage !== 'harmonize' && stage !== 'diffusion') {
						return tryNext();
					}
					task.setAttribute('stage', stage + ':running');
					task.save(function () { callback(null, task, stage); });
				});
			}());
		});
	}

	/**
	 * harmonize works on the composite PHP already stashed; diffusion works on
	 * the original group photo.
	 */
	function loadInput(task, stage, cb) {
		if (stage === 'harmonize') {
			return fs.readFile(task.getAttribute('compositePath'), cb);
		}
		Streams.Stream.fetch(null,
			task.getAttribute('photoPublisherId'),
			task.getAttribute('photoStreamName'),
		function (err, photo) {
			if (err || !photo) { return cb(err || new Error('no group photo')); }
			fs.readFile(Q.url2filename(photo.iconUrl('1000x')), cb);
		});
	}

	function run(task, stage) {
		var publisherId = task.fields.publisherId;
		var prompt = task.getAttribute('prompt');

		Streams.Participant.SELECT('userId').where({
			publisherId: publisherId,
			streamName: task.fields.name,
			state: 'participating'
		}).execute(function (err, rows) {
			var userIds = (rows || []).map(function (r) { return r.userId; });

			loadInput(task, stage, function (err, input) {
				if (err) { return fail(task, err); }

				var options = {
					images: [input],
					format: 'png',
					model: config.model || 'gpt-image-2.5-sunburst',
					size: size,
					timeout: timeout
				};

				if (streams) {
					options.partialImages = partials;
					options.onPartial = function (buffer, index, total) {
						// Straight to the phones. Not a message, not an
						// ephemeral — 100KB does not belong in either.
						var b64 = buffer.toString('base64');
						userIds.forEach(function (userId) {
							Users.Socket.emitToUser(userId, 'Games/photo/partial', {
								publisherId: publisherId,
								streamName: task.fields.name,
								index: index,
								total: total,
								b64: b64
							});
						});
						// Everyone else in the room only needs the number to move.
						task.setAttribute('progress',
							0.7 + 0.25 * ((index + 1) / (total + 1)));
						task.save();
					};
				}

				ai.generate(prompt, options).then(function (res) {
					if (res.error || !res.data) {
						return fail(task, new Error(
							typeof res.error === 'string'
								? res.error
								: JSON.stringify(res.error || 'no image')
						));
					}
					// PHP owns stream writing, so hand the bytes back rather
					// than duplicating Q_Image::save, the icon sizes, the
					// relation and the round message in JavaScript.
					Q.Utils.queryPHP({
						'Q/method': 'Games/finishRender',
						publisherId: publisherId,
						taskStreamName: task.fields.name,
						data: res.data.toString('base64')
					}, function () {
						console.log('finished ' + task.fields.name);
						setTimeout(loop, 0);
					});
				}).catch(function (e) { fail(task, e); });
			});
		});
	}

	function fail(task, err) {
		console.error('Games/render.js: ' + (err && err.message));
		var attempts = (parseInt(task.getAttribute('attempts'), 10) || 0) + 1;
		var max = parseInt(config.maxAttempts || 3, 10);
		task.setAttribute('attempts', attempts);
		// Back to the staged stage while attempts remain, so a provider having a
		// bad minute does not permanently lose someone's group photo.
		task.setAttribute('stage', attempts >= max
			? 'failed'
			: String(task.getAttribute('stage')).replace(':running', ''));
		task.setAttribute('error', String(err && err.message).slice(0, 500));
		task.save(function () { setTimeout(loop, pollMs); });
	}

	function loop() {
		nextTask(function (err, task, stage) {
			if (err) { console.error(err); }
			if (!task) { return setTimeout(loop, pollMs); }
			run(task, stage);
		});
	}

	console.log('Games/render.js: watching for staged photo tasks');
	loop();
});
