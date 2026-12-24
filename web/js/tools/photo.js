(function ($, window, undefined) {

/**
 * The fantasy photo flow, composed from what Streams already provides.
 *
 * Three pieces, none of them reimplemented here:
 *
 *   Q/imagepicker      takes the photo and uploads it, the same way the invite
 *                      dialog's "Take Group Photo" button does
 *   Streams/groupPhoto shows it, draws boxes from the stream's `predictions`
 *                      attribute (written by AI_Image.estimateFaces on node),
 *                      falls back to tap-and-crop when there are none, and
 *                      fires onChoose with the crop
 *   Streams/task       the render job as a stream — this tool watches
 *                      onAttribute('progress') rather than polling anything
 *
 * The flow: one person shoots, the round's QR goes around the huddle, everyone
 * opens it and taps their own face. That gesture is already how the invite flow
 * picks a profile icon, which is why it needs no explaining to anyone who has
 * joined a Qbix community before — and it is what attaches a name to each crop.
 *
 * @class Games photo
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId
 * @param {String} options.roundStreamName
 * @param {String} [options.photoStreamName] set when arriving via the QR
 */
Q.Tool.define("Games/photo", function (options) {
	var tool = this;
	var state = tool.state;

	if (!state.publisherId || !state.roundStreamName) {
		throw new Q.Error("Games/photo: publisherId and roundStreamName are required");
	}
	// Show share controls automatically after the composite develops
	state.onDeveloped.set(function () {
		tool.showShare();
	}, tool);

	// Offer profile pic enhancement after the user claims their face
	state.onClaimed.set(function (faceSlot) {
		tool.offerEnhance(faceSlot);
	}, tool);

	// Arriving with a photo means the QR was scanned: go straight to claiming.
	state.photoStreamName ? tool.showPhoto() : tool.showShutter();
},

{
	publisherId: null,
	roundStreamName: null,
	photoStreamName: null,
	developSeconds: 9,
	onShot: new Q.Event(),
	onClaimed: new Q.Event(),
	onDeveloped: new Q.Event(),
	onError: new Q.Event()
},

{
	/**
	 * The shooter's view. Q/imagepicker handles camera, crop and upload.
	 */
	showShutter: function () {
		var tool = this;
		var state = tool.state;
		Q.Template.render('Games/photo/shutter', { text: tool.text },
		function (err, html) {
			if (err) { return console.warn(err); }
			tool.element.innerHTML = html;
			var $button = tool.$('.Games_photo_shutter');
			var subpath = 'Games/' + Q.Users.loggedInUserId().splitId()
				+ '/' + Q.normalize(state.roundStreamName);

			$button.plugin('Q/imagepicker', {
				saveSizeName: 'Streams/invite/groupPhoto',
				path: 'Q/uploads/Streams',
				subpath: subpath,
				save: 'Streams/invite/groupPhoto',
				onSuccess: function () {
					Q.req('Games/photo', ['photo'], function (err, res) {
						var msg = Q.firstErrorMessage(err, res && res.errors);
						if (msg) { return state.onError.handle.call(tool, msg); }
						state.photoStreamName = res.slots.photo.name;
						state.onShot.handle.call(tool, res.slots.photo);
						tool.showPhoto();
					}, {
						method: 'POST',
						fields: {
							publisherId: state.publisherId,
							roundStreamName: state.roundStreamName,
							action: 'shoot',
							subpath: subpath
						}
					});
				}
			});
		});
	},

	/**
	 * Everyone's view: the photo, with face boxes to tap.
	 *
	 * Streams/groupPhoto does the work. It reads `predictions` off the stream if
	 * face detection has run and lets people drag the boxes to correct them; with
	 * no predictions it falls back to tapping and cropping in a viewport dialog.
	 * Either way onChoose hands back a data URL.
	 */
	showPhoto: function () {
		var tool = this;
		var state = tool.state;

		Q.Streams.retainWith(tool).get(
			state.publisherId, state.photoStreamName,
			function (err) {
				if (err) { return state.onError.handle.call(tool, err); }
				var photo = this;
				tool.photoStream = photo;

				Q.Template.render('Games/photo/claim', { text: tool.text },
				function (err, html) {
					if (err) { return console.warn(err); }
					tool.element.innerHTML = html;

					var el = Q.Tool.setUpElement('div', 'Streams/groupPhoto', {
						photoUrl: photo.iconUrl('1000x'),
						publisherId: photo.fields.publisherId,
						streamName: photo.fields.name,
						onChoose: function (dataUrl) {
							tool.claimFace(dataUrl);
						},
						onSkip: function () {
							tool.element.classList.add('Games_photo_skipped');
						}
					}, 'gp', tool.prefix);
					tool.$('.Games_photo_group')[0].appendChild(el);
					Q.activate(el);

					// The count going up is how a huddle knows whether to keep
					// passing the phone around.
					photo.onMessage('Games/photo/claimed').set(function (msg) {
						var inst = JSON.parse(msg.instructions || '{}');
						var $n = tool.$('.Games_photo_claimed');
						if ($n.length) { $n.text(inst.claimed); }
					}, tool);

					tool._bindEvents();
				});
			}
		);
	},

	claimFace: function (dataUrl, box) {
		var tool = this;
		var state = tool.state;
		Q.req('Games/face', ['face'], function (err, res) {
			var msg = Q.firstErrorMessage(err, res && res.errors);
			if (msg) { return state.onError.handle.call(tool, msg); }
			tool.element.classList.add('Games_photo_claimedMine');
			state.onClaimed.handle.call(tool, res.slots.face);
		}, {
			method: 'POST',
			fields: {
				publisherId: state.publisherId,
				photoStreamName: state.photoStreamName,
				data: dataUrl,
				box: box ? JSON.stringify(box) : ''
			}
		});
	},

	/**
	 * Start the render and watch the task stream.
	 */
	render: function () {
		var tool = this;
		var state = tool.state;
		Q.req('Games/photo', ['task'], function (err, res) {
			var msg = Q.firstErrorMessage(err, res && res.errors);
			if (msg) { return state.onError.handle.call(tool, msg); }
			tool.watchTask(res.slots.task.publisherId, res.slots.task.streamName);
		}, {
			method: 'POST',
			fields: {
				publisherId: state.publisherId,
				roundStreamName: state.roundStreamName,
				action: 'render'
			}
		});
	},

	/**
	 * Watch a Streams/task. No polling: the task's progress attribute changes
	 * and Streams delivers that over the socket, which is what Streams/task the
	 * tool already relies on.
	 */
	watchTask: function (publisherId, streamName) {
		var tool = this;
		var state = tool.state;

		tool.develop(tool.photoStream && tool.photoStream.iconUrl('1000x'), null);

		Q.Streams.retainWith(tool).get(publisherId, streamName, function (err) {
			if (err) {
				tool.stopDevelop();
				return state.onError.handle.call(tool, err);
			}
			var task = this;
			tool.task = task;
			tool.developProgress(task.getAttribute('progress') || 0);

			task.onAttribute('progress').set(function (attributes) {
				tool.developProgress(attributes.progress || 0);
			}, tool);

			// Partial frames arrive straight from the node worker over this
			// user's socket — not as messages or ephemerals, because a base64
			// partial is 100KB and streams_message.instructions is 8191 bytes.
			// At most three of them exist, which is a slideshow, so the blur
			// decay is what carries the seconds in between.
			Q.Socket.onEvent('Games/photo/partial').set(function (data) {
				if (data.streamName !== streamName) { return; }
				tool.develop(null, 'data:image/png;base64,' + data.b64);
				tool.developProgress(0.7 + 0.25 * ((data.index + 1) / (data.total + 1)));
			}, tool);

			task.onMessage('Streams/task/complete').set(function () {
				var name = task.getAttribute('imageStreamName');
				Q.Streams.get(publisherId, name, function () {
					tool.develop(null, this.iconUrl('1000x'), true);
					tool.imageStreamName = name;
					state.onDeveloped.handle.call(tool, this);
				});
			}, tool);

			task.onMessage('Streams/task/error').set(function () {
				tool.stopDevelop();
				state.onError.handle.call(tool,
					task.getAttribute('error') || 'render failed');
			}, tool);
		});
	},

	/**
	 * The develop animation. Four parts, and it is doing real work rather than
	 * decorating: a render produces a handful of progress updates over several
	 * seconds, and without something carrying the time between them the whole
	 * thing reads as a spinner with a picture at the end.
	 *
	 * 1. Blur decays exponentially toward a floor and never reaches it.
	 *    Ease-to-target freezes on arrival; decay-to-floor does not, so a job
	 *    stuck on face 4 of 6 still visibly moves. The floor drops with progress.
	 * 2. Frame zero is the real group photo at maximum blur dissolving into the
	 *    fantasy version — transformation rather than loading, and it fills the
	 *    dead first second while the first model call is in flight.
	 * 3. Two stacked layers cross-fade. A hard swap pops even at high blur,
	 *    because the colour mass shifts all at once.
	 * 4. saturate 0.35→1 and sepia 0.55→0 ramp on the same filter string, so
	 *    free. Without it the sequence still reads as loading.
	 *
	 * The layers are sized small in CSS and upscaled; blur(40px) on a 1024px
	 * image stutters on mid-range Android, which is most of a party.
	 */
	develop: function (from, to, final) {
		var tool = this;
		var stage = tool.$('.Games_photo_stage')[0];
		if (!stage) { return; }

		if (!tool._layers) {
			tool._layers = [document.createElement('div'), document.createElement('div')];
			tool._layers.forEach(function (el) {
				el.className = 'Games_photo_layer';
				stage.appendChild(el);
			});
			tool._front = 0;
			tool._progress = 0;
		}
		if (from) {
			tool._layers[tool._front].style.backgroundImage = 'url(' + from + ')';
			tool._layers[tool._front].style.opacity = 1;
		}
		if (to) {
			var back = 1 - tool._front;
			tool._layers[back].style.backgroundImage = 'url(' + to + ')';
			tool._fading = { from: tool._front, to: back, started: null };
		}
		tool._final = !!final;
		if (!tool._raf) {
			tool._start = null;
			tool._tick();
		}
	},

	developProgress: function (fraction) {
		this._progress = Math.max(this._progress || 0, fraction || 0);
	},

	_tick: function () {
		var tool = this;
		tool._raf = requestAnimationFrame(function (now) {
			if (tool._start === null) { tool._start = now; }
			var elapsed = (now - tool._start) / 1000;
			var seconds = tool.state.developSeconds;

			var floor = 4 + (1 - (tool._progress || 0)) * 10;
			var blur = floor + (40 - floor) * Math.exp(-elapsed / (seconds * 0.28));
			if (tool._final) {
				if (tool._finalAt === undefined) { tool._finalAt = elapsed; }
				blur = Math.max(0, blur * Math.exp(-(elapsed - tool._finalAt) / 0.6));
			}

			var k = Math.min(1, elapsed / seconds);
			var filter = 'blur(' + blur.toFixed(2) + 'px) saturate('
				+ (0.35 + 0.65 * k).toFixed(2) + ') sepia('
				+ (0.55 * (1 - k)).toFixed(2) + ')';
			tool._layers.forEach(function (el) { el.style.filter = filter; });

			if (tool._fading) {
				if (tool._fading.started === null) { tool._fading.started = elapsed; }
				var f = Math.min(1, (elapsed - tool._fading.started) / 1.1);
				tool._layers[tool._fading.to].style.opacity = f;
				tool._layers[tool._fading.from].style.opacity = 1 - f;
				if (f >= 1) {
					tool._front = tool._fading.to;
					tool._fading = null;
				}
			}

			if (tool._final && blur < 0.15) {
				tool._layers.forEach(function (el) { el.style.filter = 'none'; });
				tool.element.classList.add('Games_photo_developed');
				tool._raf = null;
				return;
			}
			tool._tick();
		});
	},

	stopDevelop: function () {
		if (this._raf) { cancelAnimationFrame(this._raf); this._raf = null; }
	},

	_bindEvents: function () {
		var tool = this;
		$(tool.element).on('click.Games_photo', '.Games_photo_develop', function () {
			tool.render();
		});
	},

	/**
	 * Show share controls once the composite is developed.
	 * navigator.share on mobile with the image as a file; copy-link and
	 * WhatsApp/Telegram deep links as fallbacks everywhere.
	 */
	showShare: function () {
		var tool = this;
		var state = tool.state;
		if (!tool.imageStreamName) { return; }

		Q.Streams.get(state.publisherId, tool.imageStreamName, function () {
			var stream = this;
			var imageUrl = stream.iconUrl('');
			var caption = stream.fields.getAttribute
				? stream.getAttribute('caption')
				: (stream.attributes && JSON.parse(stream.attributes || '{}').caption) || '';
			var scenarioTitle = stream.getAttribute
				? stream.getAttribute('scenarioId')
				: '';

			// Build the shareable page URL
			var shareUrl = Q.url('Games/photo/' + state.publisherId
				+ '/' + Q.normalize(stream.getAttribute('roundStreamName') || state.roundStreamName)
				+ '?imageStreamName=' + encodeURIComponent(stream.fields.name));
			var shareTitle = caption || scenarioTitle || 'Fantasy Group Photo';
			// Suggest a caption for Instagram — they strip text from
			// navigator.share but people can paste it manually.
			var shareTag = Q.getObject('Games.share.tag', Q) || '#FantasyPhoto';
			var shareCaption = (caption ? caption + ' ' : '')
				+ shareTag + ' ' + shareUrl;

			Q.Template.render('Games/photo/share', {
				text: tool.text,
				shareUrl: shareUrl,
				caption: caption,
				shareCaption: shareCaption
			}, function (err, html) {
				if (err) { return; }
				var container = tool.$('.Games_photo_shareArea')[0];
				if (!container) {
					container = document.createElement('div');
					container.className = 'Games_photo_shareArea';
					tool.element.appendChild(container);
				}
				container.innerHTML = html;

				// Gallery link
				var galleryUrl = Q.url('Games/gallery/' + state.publisherId
					+ '/' + Q.normalize(stream.getAttribute('roundStreamName') || state.roundStreamName));
				tool.$('.Games_photo_galleryLink').attr('href', galleryUrl);

				// navigator.share with image file — the best path on mobile
				tool.$('.Games_photo_shareNative').on(Q.Pointer.fastclick, function () {
					tool._shareNative(imageUrl, shareTitle, shareUrl);
				});

				// WhatsApp deep link
				tool.$('.Games_photo_shareWhatsApp').on(Q.Pointer.fastclick, function () {
					var text = shareTitle + ' ' + shareUrl;
					window.open('https://api.whatsapp.com/send?text=' + encodeURIComponent(text));
				});

				// Telegram deep link
				tool.$('.Games_photo_shareTelegram').on(Q.Pointer.fastclick, function () {
					window.open('https://t.me/share/url?url='
						+ encodeURIComponent(shareUrl)
						+ '&text=' + encodeURIComponent(shareTitle));
				});

				// Copy link
				tool.$('.Games_photo_copyLink').on(Q.Pointer.fastclick, function () {
					tool._copyText(shareUrl, tool.$('.Games_photo_copyLink'));
				});

				// Copy caption (for Instagram — they ignore text in share sheets)
				tool.$('.Games_photo_copyCaption').on(Q.Pointer.fastclick, function () {
					tool._copyText(shareCaption, tool.$('.Games_photo_copyCaption'));
				});
			});
		});
	},

	_shareNative: function (imageUrl, title, url) {
		var tool = this;
		if (!navigator.share) {
			// Fallback: copy the URL
			tool._copyText(url, tool.$('.Games_photo_copyLink'));
			return;
		}
		// Fetch the image as a blob so we can share it as a file.
		// navigator.share({ files }) works on iOS 15+ and Android Chrome 93+.
		fetch(imageUrl).then(function (r) { return r.blob(); }).then(function (blob) {
			var file = new File([blob], 'fantasy-photo.png', { type: blob.type });
			var data = { title: title, url: url };
			if (navigator.canShare && navigator.canShare({ files: [file] })) {
				data.files = [file];
			}
			navigator.share(data).catch(function () { /* user cancelled */ });
		}).catch(function () {
			// Image fetch failed — share without the file
			navigator.share({ title: title, url: url }).catch(function () {});
		});
	},

	_copyText: function (text, $button) {
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(function () {
				if ($button && $button.length) {
					var orig = $button.text();
					$button.text('Copied!');
					setTimeout(function () { $button.text(orig); }, 1500);
				}
			});
		} else {
			var ta = document.createElement('textarea');
			ta.value = text;
			ta.style.position = 'fixed';
			ta.style.left = '-9999px';
			document.body.appendChild(ta);
			ta.select();
			document.execCommand('copy');
			document.body.removeChild(ta);
			if ($button && $button.length) {
				var orig = $button.text();
				$button.text('Copied!');
				setTimeout(function () { $button.text(orig); }, 1500);
			}
		}
	},

	/**
	 * Offer to enhance the claimed face as a profile pic via AI.
	 * Only shown after claiming when AI is available.
	 */
	offerEnhance: function (faceData) {
		var tool = this;
		var state = tool.state;

		Q.Template.render('Games/photo/enhance', { text: tool.text },
		function (err, html) {
			if (err) { return; }
			var container = tool.$('.Games_photo_enhanceArea')[0];
			if (!container) {
				container = document.createElement('div');
				container.className = 'Games_photo_enhanceArea';
				tool.element.appendChild(container);
			}
			container.innerHTML = html;

			tool.$('.Games_photo_enhanceButton').on(Q.Pointer.fastclick, function () {
				var $btn = $(this);
				$btn.addClass('Q_working');
				Q.req('Games/enhance', ['enhanced'], function (err, res) {
					$btn.removeClass('Q_working');
					var msg = Q.firstErrorMessage(err, res && res.errors);
					if (msg) {
						return state.onError.handle.call(tool, msg);
					}
					var enhanced = res.slots.enhanced;
					// Show the enhanced version and offer to set as profile pic
					tool.$('.Games_photo_enhancedPreview')
						.attr('src', enhanced.iconUrl)
						.show();
					tool.$('.Games_photo_setAsAvatar').show()
						.on(Q.Pointer.fastclick, function () {
							Q.req('Games/enhance', ['set'], function (err2) {
								var msg2 = Q.firstErrorMessage(err2, err2);
								if (msg2) { return; }
								tool.$('.Games_photo_enhanceArea')
									.html('<p>' + (tool.text.AvatarUpdated || 'Profile pic updated!') + '</p>');
							}, {
								method: 'POST',
								fields: {
									publisherId: state.publisherId,
									imageStreamName: enhanced.streamName,
									action: 'setAvatar'
								}
							});
						});
				}, {
					method: 'POST',
					fields: {
						publisherId: state.publisherId,
						photoStreamName: state.photoStreamName,
						action: 'enhance'
					}
				});
			});
		});
	},

	Q: {
		beforeRemove: function () {
			this.stopDevelop();
			$(this.element).off('.Games_photo');
		}
	}
});

Q.Template.set('Games/photo/shutter',
	'<div class="Games_photo">' +
	'<button class="Games_photo_shutter Q_button">{{text.Shoot}}</button>' +
	'</div>'
);

Q.Template.set('Games/photo/claim',
	'<div class="Games_photo">' +
	'<div class="Games_photo_group"></div>' +
	'<div class="Games_photo_stage"></div>' +
	'<div class="Games_photo_controls">' +
	'<span class="Games_photo_status">' +
	'<span class="Games_photo_claimed">0</span> {{text.Claimed}}</span>' +
	'<button class="Games_photo_develop Q_button">{{text.Develop}}</button>' +
	'</div>' +
	'<div class="Games_photo_shareArea"></div>' +
	'<div class="Games_photo_enhanceArea"></div>' +
	'</div>'
);

Q.Template.set('Games/photo/share',
	'<div class="Games_photo_share">' +
	'<div class="Games_photo_shareButtons">' +
	'<button class="Games_photo_shareNative Q_button">{{text.Share}}</button>' +
	'<button class="Games_photo_shareWhatsApp Q_button">WhatsApp</button>' +
	'<button class="Games_photo_shareTelegram Q_button">Telegram</button>' +
	'<button class="Games_photo_copyLink Q_button">{{text.CopyLink}}</button>' +
	'</div>' +
	'<div class="Games_photo_caption">' +
	'<p class="Games_photo_captionText">{{shareCaption}}</p>' +
	'<button class="Games_photo_copyCaption Q_button">{{text.CopyCaption}}</button>' +
	'</div>' +
	'<a href="#" class="Games_photo_galleryLink">{{text.SeeAll}}</a>' +
	'</div>'
);

Q.Template.set('Games/photo/enhance',
	'<div class="Games_photo_enhance">' +
	'<p>{{text.EnhanceOffer}}</p>' +
	'<button class="Games_photo_enhanceButton Q_button">{{text.Enhance}}</button>' +
	'<img class="Games_photo_enhancedPreview" style="display:none" />' +
	'<button class="Games_photo_setAsAvatar Q_button" style="display:none">' +
	'{{text.SetAsAvatar}}</button>' +
	'</div>'
);

})(window.jQuery, window);
