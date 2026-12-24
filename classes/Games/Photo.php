<?php
/**
 * @module Games
 */
/**
 * The fantasy group photo pipeline.
 *
 * Built on what Streams already has, which turned out to be most of it:
 *
 *   Streams/groupPhoto      the tool that shows a photo, draws face boxes from
 *                           the stream's `predictions` attribute, and lets
 *                           someone tap their own face and crop it
 *   AI_Image.estimateFaces  node-side face detection (face-api.js, or tfjs)
 *                           that writes those predictions onto the image stream
 *   Streams/task            a job as a stream: `state` and `progress`
 *                           attributes, Streams/task/progress|complete|error
 *                           messages, and an `extend` table for the payload.
 *                           readLevel 0 by default, so the payload is private
 *                           without any special handling
 *
 * So there is no job table and no polling endpoint. A render is a Streams/task
 * stream, and phones watch it with `stream.onAttribute('progress')` exactly the
 * way the Streams/task tool already does.
 *
 * The identity model matters more than the pipeline. One person shoots the
 * group photo, the QR code gets passed around, and each person taps their own
 * face — the same gesture the invite flow already uses for picking a profile
 * icon. That is what attaches a name to each crop. Cropping N anonymous squares
 * off one phone produces a composite where nothing knows whose face is whose,
 * which forecloses per-person results, "you were the wizard", and every version
 * of this where somebody wants their own picture back afterwards.
 *
 * Each claimed face is a Streams/image published by that user and related to
 * the group photo with type Games/face, so seat order is relation weight and
 * none of it needs a table.
 *
 * @class Games_Photo
 * @abstract
 */
abstract class Games_Photo
{
	/**
	 * Relation type from a claimed face back to the group photo.
	 */
	const FACE = 'Games/face';

	/**
	 * Relation type from a finished composite to its round.
	 */
	const PHOTO = 'Games/photos';

	/**
	 * Relation type from a render task to its round.
	 */
	const RENDER = 'Games/renders';

	/**
	 * Whether the AI plugin is installed and configured for image work.
	 * @method aiAvailable
	 * @static
	 * @return {boolean}
	 */
	static function aiAvailable()
	{
		if (!class_exists('AI_Image', true)) {
			return false;
		}
		$adapter = Q_Config::get('Games', 'photo', 'adapter', 'openai');
		try {
			return (bool)AI_Image::create($adapter);
		} catch (Exception $e) {
			return false;
		}
	}

	/**
	 * Ask node to detect faces and write them onto the group photo stream as a
	 * `predictions` attribute, which is what Streams/groupPhoto renders.
	 *
	 * Fire and forget. The tool falls back to tap-and-crop when there are no
	 * predictions, so this failing quietly costs a little convenience and
	 * nothing else — which is why it is allowed to.
	 *
	 * @method detectFaces
	 * @static
	 * @param {Streams_Stream} $photoStream a Streams/image
	 * @param {string} $imagePath absolute path to the uploaded file
	 * @return {boolean}
	 */
	static function detectFaces($photoStream, $imagePath)
	{
		if (!is_file($imagePath)) {
			return false;
		}
		Q_Utils::sendToNode(array(
			'Q/method' => 'AI/Image/estimateFaces',
			'imagePath' => $imagePath,
			'publisherId' => $photoStream->publisherId,
			'streamName' => $photoStream->name
		));
		return true;
	}

	/**
	 * Record that a user claimed a face on a group photo.
	 *
	 * The crop is published by that user, which is the point — it is their face
	 * and it stays theirs. Relating it to the photo rather than storing a row
	 * makes seat order just relation weight, and lets the composite read the
	 * roster with one Streams::related call.
	 *
	 * @method claimFace
	 * @static
	 * @param {Streams_Stream} $photoStream
	 * @param {string} $userId
	 * @param {string} $data binary image of their cropped face
	 * @param {array} [$box] optional bounding box, for redrawing later
	 * @return {Streams_Stream}
	 */
	static function claimFace($photoStream, $userId, $data, $box = null)
	{
		$name = 'Streams/image/face/'
			. Q_Utils::normalize($photoStream->name) . '/' . Q_Utils::normalize($userId);

		$face = Streams::fetchOneOrCreate($userId, $userId, $name, array(
			'type' => 'Streams/image',
			'fields' => array(
				'title' => Streams::displayName($userId, array('short' => true)),
				'attributes' => Q::json_encode(array(
					'fromPublisherId' => $photoStream->publisherId,
					'fromStreamName' => $photoStream->name,
					'box' => $box
				))
			),
			'skipAccess' => true
		), $results);

		$subpath = Q_Utils::splitId($userId, 3, '/') . '/' . $name . '/' . time();
		$result = Q_Image::save(array(
			'data' => $data,
			'path' => 'Q/uploads/Streams',
			'subpath' => $subpath,
			'save' => 'Streams/invite/groupPhoto',
			'skipAccess' => true
		));
		if (!empty($result)) {
			$url = $result[''];
			$face->icon = Q_Valid::url($url) ? $url : '{{baseUrl}}/' . $url;
			$face->save();
		}

		// Weight is the order faces were claimed, which is the order the QR came
		// around, which is close enough to where people were standing.
		Streams::relate(
			$userId,
			$photoStream->publisherId, $photoStream->name,
			self::FACE,
			$userId, $face->name,
			array('weight' => time(), 'skipAccess' => true)
		);

		return $face;
	}

	/**
	 * Everyone who has claimed a face on this photo, in claim order.
	 * @method claimedFaces
	 * @static
	 * @return {array} userId => Streams_Stream
	 */
	static function claimedFaces($photoStream)
	{
		list($relations, $streams) = Streams::related(
			null,
			$photoStream->publisherId, $photoStream->name, true,
			array('type' => self::FACE, 'limit' => 50, 'ascending' => true, 'skipAccess' => true)
		);
		$faces = array();
		foreach ($relations as $relation) {
			$key = $relation->fromPublisherId . "\t" . $relation->fromStreamName;
			if (isset($streams[$key])) {
				$faces[$relation->fromPublisherId] = $streams[$key];
			}
		}
		return $faces;
	}

	/**
	 * Create the render job as a Streams/task stream.
	 *
	 * readLevel 0 comes from the Streams/task defaults, so the instructions are
	 * unreadable by anyone the task is not explicitly shared with. The people in
	 * the photo are joined, which is how their phones get progress.
	 *
	 * @method createTask
	 * @static
	 * @param {Streams_Stream} $roundStream
	 * @param {Streams_Stream} $photoStream
	 * @param {string} $scenarioId
	 * @param {string} [$groupStreamName='']
	 * @return {Streams_Stream}
	 */
	static function createTask($roundStream, $photoStream, $scenarioId, $groupStreamName = '')
	{
		$publisherId = $roundStream->publisherId;
		$faces = self::claimedFaces($photoStream);

		$task = Streams::create($publisherId, $publisherId, 'Streams/task', array(
			'title' => 'Developing group photo',
			'attributes' => Q::json_encode(array(
				'state' => 'unassigned',
				'progress' => 0,
				'items' => count($faces),
				'processed' => 0,
				'scenarioId' => $scenarioId,
				'roundStreamName' => $roundStream->name,
				'groupStreamName' => $groupStreamName,
				'photoPublisherId' => $photoStream->publisherId,
				'photoStreamName' => $photoStream->name
			))
		), array(
			'relate' => array(
				'publisherId' => $publisherId,
				'streamName' => $roundStream->name,
				'type' => self::RENDER,
				'weight' => time()
			),
			'skipAccess' => true
		));

		// The roster goes in the extend table rather than the attributes,
		// because a roster can be long and `attributes` is varchar(1023).
		$task->instructions = Q::json_encode(array('faces' => array_keys($faces)));
		$task->save();

		foreach ($faces as $userId => $face) {
			$task->join(array('userId' => $userId, 'subscribed' => true));
		}
		return $task;
	}

	/**
	 * Where the faces come from.
	 *
	 *   groupPhoto  everyone is in a room; one photo, QR passed around, each
	 *               person taps their own face
	 *   avatars     use the avatar people already have. No photo, no scanning,
	 *               no huddle
	 *   auto        avatars for anyone who has one, group photo for the rest
	 *
	 * This is the axis the deck calls Modalities, and it is mechanical rather
	 * than cosmetic. Remote attendees cannot be in a group photo and cannot scan
	 * each other, so livestream mode has to source faces from avatars or it has
	 * no game. Hybrid needs both at once, which is what `auto` is for.
	 *
	 * @method faceSource
	 * @static
	 * @param {Streams_Stream} [$hostStream] to read the host's modality
	 * @return {string}
	 */
	static function faceSource($hostStream = null)
	{
		if ($hostStream) {
			$modality = $hostStream->getAttribute('modality', null);
			if ($modality) {
				$configured = Q_Config::get(
					'Games', 'modalities', $modality, 'photoSource', null
				);
				if ($configured) {
					return $configured;
				}
			}
		}
		return Q_Config::get('Games', 'photo', 'source', 'groupPhoto');
	}

	/**
	 * A user's avatar as a cutout, preferring the background-removed variant the
	 * AI plugin writes beside the original.
	 *
	 * Falling back to the plain icon when there is no cutout, and letting
	 * cutout() deal with it, means this works whether or not AI/faces/enhance
	 * has ever been turned on — the difference is one model call per person per
	 * game instead of zero.
	 *
	 * @method avatarData
	 * @static
	 * @param {string} $userId
	 * @return {array|null} array('data' => binary, 'cut' => bool)
	 */
	static function avatarData($userId)
	{
		$user = Users_User::fetch($userId, false);
		if (!$user or !$user->icon) {
			return null;
		}
		$size = Q_Config::get('AI', 'faces', 'size', '1000');
		$suffix = class_exists('AI_Faces', true) ? AI_Faces::SUFFIX : '-nobg';

		foreach (array($size . $suffix, $size, '') as $which) {
			$url = $user->iconUrl($which ? $which . '.png' : null);
			if (!$url) {
				continue;
			}
			$path = Q_Uri::filenameFromUrl($url);
			$data = ($path and is_file($path))
				? file_get_contents($path)
				: (Q_Valid::url($url) ? Q_Utils::get($url, null, true) : null);
			if ($data) {
				return array('data' => $data, 'cut' => ($which === $size . $suffix));
			}
		}
		return null;
	}

	/**
	 * Cutouts for a set of users, from avatars rather than a group photo.
	 *
	 * An avatar that already went through AI/faces is used as-is: it is a
	 * forward-facing cutout on transparency, which is exactly what a slot wants,
	 * and running it through the model a second time would cost money to make
	 * the likeness slightly worse.
	 *
	 * @method cutoutsFromAvatars
	 * @static
	 * @param {array} $userIds
	 * @param {callable} [$onProgress] called with (processed, total)
	 * @return {array} binary PNGs, in the order given
	 */
	static function cutoutsFromAvatars(array $userIds, $onProgress = null)
	{
		$cutouts = array();
		$i = 0;
		foreach ($userIds as $userId) {
			$avatar = self::avatarData($userId);
			if ($avatar) {
				$cutouts[] = $avatar['cut']
					? $avatar['data']            // already a cutout; leave it alone
					: self::cutout($avatar['data']);
			}
			++$i;
			if (is_callable($onProgress)) {
				call_user_func($onProgress, $i, count($userIds));
			}
		}
		return $cutouts;
	}

	/**
	 * Cut one face out, background removed.
	 *
	 * One face per call. Batching several into a single prompt is what destroys
	 * likeness, and it is the most tempting optimization here.
	 *
	 * @method cutout
	 * @static
	 * @param {string} $imageData
	 * @param {array} [$options]
	 * @return {string} binary PNG with transparency
	 */
	static function cutout($imageData, $options = array())
	{
		if (!self::aiAvailable()) {
			return self::ovalCrop($imageData);
		}
		$adapter = Q_Config::get('Games', 'photo', 'adapter', 'openai');
		$ai = AI_Image::create($adapter);

		$result = $ai->generate(
			AI_Image::promptFace(Q::ifset($options, 'animal', null)),
			array(
				'images' => array($imageData),
				'format' => 'png',
				'model' => Q_Config::get('Games', 'photo', 'model', 'gpt-image-2.5-sunburst'),
				'size' => Q_Config::get('Games', 'photo', 'faceSize', '1024x1024'),
				'timeout' => (int)Q_Config::get('Games', 'photo', 'timeout', 60)
			)
		);
		if (!empty($result['error']) or empty($result['data'])) {
			// One bad face in a group of six should cost that person a good
			// likeness, not cost everyone the photo.
			Q::log('Games_Photo: cutout failed, falling back to crop: '
				. Q::json_encode(Q::ifset($result, 'error', 'no data')));
			return self::ovalCrop($imageData);
		}
		return $result['data'];
	}

	/**
	 * How the composite gets made. Three modes, and the choice is a real
	 * tradeoff rather than one being correct.
	 *
	 *   slots      Cut each face out (one model call each), then GD places them
	 *              into fixed scenario slots. Identity holds, because no call
	 *              ever sees more than one face. Deterministic and instant once
	 *              the cutouts exist. Looks pasted on: flat lighting, hard
	 *              edges, no contact shadows, faces that do not sit in the scene.
	 *
	 *   diffusion  One images/edits call with the whole group photo attached and
	 *              a scene prompt. Coherent lighting and style, scenarios can be
	 *              generated rather than commissioned, and it is the only mode
	 *              that produces intermediate frames worth showing. But it is
	 *              exactly the multi-face identity problem: a model editing a
	 *              six-person photo drifts faces, and people notice their own
	 *              face being wrong before they notice anything else.
	 *
	 *   hybrid     Cutouts and GD as in slots, then one edit pass over the
	 *              finished composite whose job is lighting and blending rather
	 *              than identity. Faces arrive already correct and the model is
	 *              asked not to touch them. This is the default.
	 *
	 * The mode also decides where the render finishes. slots completes in PHP.
	 * diffusion and hybrid hand the last pass to scripts/Games/render.js,
	 * because that pass is the one that can stream partial frames and PHP cannot
	 * hold open the SSE connection to OpenAI while a party waits.
	 *
	 * SSE is only the upstream leg. OpenAI streams partials that way and we do
	 * not get a choice about it. Delivery to phones is the ordinary Qbix socket
	 * — Users_Socket::emitToUser out, Q.Socket.onEvent in. No browser ever opens
	 * an EventSource here.
	 *
	 * @method compositeMode
	 * @static
	 * @return {string}
	 */
	static function compositeMode()
	{
		$mode = Q_Config::get('Games', 'photo', 'composite', 'hybrid');
		return in_array($mode, array('slots', 'diffusion', 'hybrid'), true)
			? $mode
			: 'hybrid';
	}

	/**
	 * The prompt for the blending pass.
	 *
	 * Worth reading carefully, because everything in it is load-shedding away
	 * from identity: the model is told the people are already correct and its
	 * job is light, colour and contact shadows. Note that images/edits has no
	 * strength parameter, so this is a request rather than a constraint — the
	 * pass can still drift faces, which is why `slots` stays available and why
	 * this is worth checking against real faces before an event rather than
	 * during one.
	 *
	 * @method harmonizePrompt
	 * @static
	 * @param {array} $scenario
	 * @return {string}
	 */
	static function harmonizePrompt(array $scenario)
	{
		$configured = Q::ifset($scenario, 'harmonizePrompt', null);
		if ($configured) {
			return $configured;
		}
		$scene = Q::ifset($scenario, 'title', 'the scene');
		return "The people in this image are already correct and must not change. "
			. "Do not alter, redraw, replace, add or remove any face. "
			. "Blend them into $scene: match the lighting direction, colour "
			. "temperature, contrast and film grain of the background, soften the "
			. "edges where each person meets the scene, and add contact shadows "
			. "so nobody looks pasted on. Keep every face exactly as it is.";
	}

	/**
	 * The prompt for a single-call diffusion composite.
	 * @method scenePrompt
	 * @static
	 * @param {array} $scenario
	 * @param {integer} $faceCount
	 * @return {string}
	 */
	static function scenePrompt(array $scenario, $faceCount)
	{
		$configured = Q::ifset($scenario, 'prompt', null);
		if ($configured) {
			return $configured;
		}
		$scene = Q::ifset($scenario, 'title', 'a fantasy scene');
		return "Place these $faceCount people into $scene. "
			. "Keep each person's face recognisable and unchanged. "
			. "Match lighting and style across the whole image.";
	}

	/**
	 * Run the blending pass in PHP.
	 *
	 * Used when no node worker is available. Produces the same output as the
	 * node path minus the partial frames, so the develop animation has nothing
	 * real to show and falls back to its own timing — which is what it is built
	 * to survive.
	 *
	 * @method harmonize
	 * @static
	 * @param {string} $composite binary PNG
	 * @param {array} $scenario
	 * @param {callable} [$onPartial] passed through when the adapter streams;
	 *   see AI_Image::supportsPartials()
	 * @return {string} binary PNG
	 */
	static function harmonize($composite, array $scenario, $onPartial = null)
	{
		if (!self::aiAvailable()) {
			return $composite;
		}
		$adapter = Q_Config::get('Games', 'photo', 'adapter', 'openai');
		$ai = AI_Image::create($adapter);
		$options = array(
			'images' => array($composite),
			'format' => 'png',
			'model' => Q_Config::get('Games', 'photo', 'model', 'gpt-image-2.5-sunburst'),
			'size' => Q_Config::get('Games', 'photo', 'compositeSize', '1024x1024'),
			'timeout' => (int)Q_Config::get('Games', 'photo', 'timeout', 60)
		);
		// Branch on the capability, not the adapter name. An adapter that cannot
		// stream never calls this, and nothing downstream has to know which.
		if (method_exists($ai, 'supportsPartials') and $ai->supportsPartials()
		and is_callable($onPartial)) {
			$options['partialImages'] = (int)Q_Config::get(
				'Games', 'photo', 'partialImages', 3
			);
			$options['onPartial'] = $onPartial;
		}
		$result = $ai->generate(self::harmonizePrompt($scenario), $options);
		if (!empty($result['error']) or empty($result['data'])) {
			// The unharmonized composite is a worse picture, not a broken one.
			Q::log('Games_Photo: harmonize failed, keeping the raw composite: '
				. Q::json_encode(Q::ifset($result, 'error', 'no data')));
			return $composite;
		}
		return $result['data'];
	}

	/**
	 * One-call composite: the whole group photo in, the finished scene out.
	 *
	 * The PHP path for diffusion mode, used when no node worker is configured.
	 * Same call the node worker makes, minus the partial frames — which is the
	 * only reason the node worker exists.
	 *
	 * Works with any adapter that accepts reference images, so nanobanana is
	 * fine here; it simply never emits a frame before the last one.
	 *
	 * @method diffuse
	 * @static
	 * @param {string} $groupPhoto binary
	 * @param {string} $prompt
	 * @param {callable} [$onPartial]
	 * @return {string} binary PNG
	 */
	static function diffuse($groupPhoto, $prompt, $onPartial = null)
	{
		if (!self::aiAvailable()) {
			// Nothing to composite with. Hand back the original rather than
			// failing — a plain group photo is a worse picture, not a broken one.
			return $groupPhoto;
		}
		$adapter = Q_Config::get('Games', 'photo', 'adapter', 'openai');
		$ai = AI_Image::create($adapter);
		$options = array(
			'images' => array($groupPhoto),
			'format' => 'png',
			'model' => Q_Config::get('Games', 'photo', 'model', 'gpt-image-2.5-sunburst'),
			'size' => Q_Config::get('Games', 'photo', 'compositeSize', '1024x1024'),
			'timeout' => (int)Q_Config::get('Games', 'photo', 'timeout', 60)
		);
		if (method_exists($ai, 'supportsPartials') and $ai->supportsPartials()
		and is_callable($onPartial)) {
			$options['partialImages'] = (int)Q_Config::get(
				'Games', 'photo', 'partialImages', 3
			);
			$options['onPartial'] = $onPartial;
		}
		$result = $ai->generate($prompt, $options);
		if (!empty($result['error']) or empty($result['data'])) {
			Q::log('Games_Photo: diffusion failed: '
				. Q::json_encode(Q::ifset($result, 'error', 'no data')));
			return $groupPhoto;
		}
		return $result['data'];
	}

	/**
	 * Composite cutouts into a scenario's slots.
	 * @method composite
	 * @static
	 * @param {array} $scenario config entry with 'base' and 'slots'
	 * @param {array} $cutouts binary PNGs, in seating order
	 * @return {string} binary PNG
	 */
	static function composite(array $scenario, array $cutouts)
	{
		$basePath = self::scenarioPath($scenario);
		if (!file_exists($basePath)) {
			throw new Q_Exception_MissingFile(array('filename' => $basePath));
		}
		$base = imagecreatefromstring(file_get_contents($basePath));
		if (!$base) {
			throw new Q_Exception_BadValue(array(
				'internal' => 'scenario base',
				'problem' => "could not read $basePath"
			));
		}
		imagealphablending($base, true);
		imagesavealpha($base, true);

		$slots = Q::ifset($scenario, 'slots', array());
		if (count($cutouts) > count($slots)) {
			Q::log('Games_Photo: ' . count($cutouts) . ' faces for '
				. count($slots) . ' slots in ' . Q::ifset($scenario, 'id', '?')
				. '; extras dropped');
		}

		foreach ($slots as $i => $slot) {
			if (empty($cutouts[$i])) {
				continue; // fewer people than slots; the scene keeps its gaps
			}
			$face = imagecreatefromstring($cutouts[$i]);
			if (!$face) {
				continue;
			}
			imagealphablending($face, true);
			imagesavealpha($face, true);

			$w = (int)$slot['w'];
			$h = (int)$slot['h'];
			$sw = imagesx($face);
			$sh = imagesy($face);

			// Scale preserving aspect, then centre. A stretched face is
			// instantly noticeable in a way a slightly small one is not.
			$scale = min($w / $sw, $h / $sh);
			$dw = (int)round($sw * $scale);
			$dh = (int)round($sh * $scale);

			$scaled = imagecreatetruecolor($dw, $dh);
			imagealphablending($scaled, false);
			imagesavealpha($scaled, true);
			imagefill($scaled, 0, 0, imagecolorallocatealpha($scaled, 0, 0, 0, 127));
			imagecopyresampled($scaled, $face, 0, 0, 0, 0, $dw, $dh, $sw, $sh);
			imagedestroy($face);

			if (!empty($slot['flip'])) {
				imageflip($scaled, IMG_FLIP_HORIZONTAL);
			}
			$angle = (float)Q::ifset($slot, 'rotate', 0);
			if ($angle) {
				$transparent = imagecolorallocatealpha($scaled, 0, 0, 0, 127);
				$rotated = imagerotate($scaled, -$angle, $transparent);
				imagealphablending($rotated, false);
				imagesavealpha($rotated, true);
				imagedestroy($scaled);
				$scaled = $rotated;
				$dw = imagesx($scaled);
				$dh = imagesy($scaled);
			}

			$x = (int)$slot['x'] + (int)round(($w - $dw) / 2);
			$y = (int)$slot['y'] + (int)round(($h - $dh) / 2);
			imagecopy($base, $scaled, $x, $y, 0, 0, $dw, $dh);
			imagedestroy($scaled);
		}

		ob_start();
		imagepng($base);
		$data = ob_get_clean();
		imagedestroy($base);
		return $data;
	}

	/**
	 * Run a task: cut every claimed face, composite, save, mark complete.
	 *
	 * Progress goes onto the task stream as an attribute and out as a
	 * Streams/task/progress message, which is what the phones already listen to.
	 * There is no polling endpoint because none is needed.
	 *
	 * @method render
	 * @static
	 * @param {Streams_Stream} $task
	 * @return {Streams_Stream} the Streams/image that was created
	 */
	static function render($task)
	{
		$publisherId = $task->publisherId;
		$instructions = Q::json_decode($task->instructions, true);
		$userIds = Q::ifset($instructions, 'faces', array());
		if (!$userIds) {
			throw new Games_Exception_BadSubmission(array(
				'reason' => 'nobody claimed a face'
			));
		}

		$photoStream = Streams::fetchOne(
			null,
			$task->getAttribute('photoPublisherId'),
			$task->getAttribute('photoStreamName'),
			true
		);
		$faces = self::claimedFaces($photoStream);
		$scenario = self::scenario($task->getAttribute('scenarioId'));

		$task->setAttribute('state', 'progress');
		$task->changed($publisherId, false, 'Streams/task/progress');

		$mode = self::compositeMode();

		// diffusion skips the cutouts entirely: the whole group photo goes to
		// the model in one call, which is the only shape that gives back
		// intermediate frames.
		if ($mode === 'diffusion') {
			$prompt = self::scenePrompt($scenario, count($userIds));
			$task->setAttribute(array(
				'stage' => 'diffusion',
				'progress' => 0.1,
				'prompt' => $prompt
			));
			$task->changed($publisherId, false, 'Streams/task/progress');

			if (Q_Config::get('Games', 'photo', 'nodeWorker', true)) {
				return null; // scripts/Games/render.js finishes it
			}
			// No node worker: do the pass here and lose the partial frames.
			// Without this check the task would sit at stage 'diffusion'
			// forever, waiting for a worker nobody configured.
			$input = self::imageData($photoStream,
				Q_Config::get('Games', 'photo', 'inputSize', '1000x'));
			if (!$input) {
				throw new Games_Exception_BadSubmission(array(
					'reason' => 'could not read the group photo'
				));
			}
			$data = self::diffuse($input, $prompt);
			$stream = self::saveImage($task, $data, $scenario);
			$task->setAttribute(array(
				'state' => 'completed',
				'progress' => 1,
				'imageStreamName' => $stream->name
			));
			$task->changed($publisherId, false, 'Streams/task/complete');
			return $stream;
		}

		// Where the faces come from depends on the modality: a room full of
		// people has a group photo, a livestream does not.
		$hostStream = null;
		$hostName = $task->getAttribute('hostStreamName');
		if ($hostName) {
			$hostStream = Streams::fetchOne(null, $publisherId, $hostName);
		}
		$source = self::faceSource($hostStream);

		if ($source === 'avatars') {
			$cutouts = self::cutoutsFromAvatars($userIds,
				function ($done, $total) use ($task, $publisherId) {
					$task->setAttribute(array(
						'processed' => $done,
						'progress' => round(($done / max(1, $total)) * 0.7, 4)
					));
					$task->changed($publisherId, false, 'Streams/task/progress');
				}
			);
			if (!$cutouts) {
				throw new Games_Exception_BadSubmission(array(
					'reason' => 'nobody has an avatar to use'
				));
			}
			$data = self::composite($scenario, $cutouts);
			return self::finishOrStage($task, $data, $scenario, $mode, $publisherId);
		}

		$cutouts = array();
		$processed = 0;
		foreach ($userIds as $userId) {
			// auto: an avatar if they have one, their tapped face otherwise.
			// Hybrid events are exactly this — some people in the room, some not.
			if ($source === 'auto') {
				$avatar = self::avatarData($userId);
				if ($avatar) {
					$cutouts[] = $avatar['cut']
						? $avatar['data']
						: self::cutout($avatar['data']);
					++$processed;
					$task->setAttribute(array(
						'processed' => $processed,
						'progress' => round(($processed / count($userIds)) * 0.7, 4)
					));
					$task->changed($publisherId, false, 'Streams/task/progress');
					continue;
				}
			}
			if (empty($faces[$userId])) {
				continue;
			}
			$data = self::faceData($faces[$userId]);
			if ($data) {
				$cutouts[] = self::cutout($data);
			}
			++$processed;
			// A job stuck on face 4 of 6 is a different problem from one that
			// never started, and this is the only place that difference shows.
			$task->setAttribute(array(
				'processed' => $processed,
				'progress' => round(($processed / count($userIds)) * 0.7, 4)
			));
			$task->changed($publisherId, false, 'Streams/task/progress');
		}
		if (!$cutouts) {
			throw new Games_Exception_BadSubmission(array('reason' => 'no usable faces'));
		}

		$data = self::composite($scenario, $cutouts);
		return self::finishOrStage($task, $data, $scenario, $mode, $publisherId);
	}

	/**
	 * The last leg, shared by every face source.
	 *
	 * hybrid stages the composite for the blending pass; slots finishes here.
	 * Extracted because the avatar path and the group-photo path differ only in
	 * where the cutouts came from, and duplicating the ending is how the two
	 * quietly stop matching.
	 *
	 * @method finishOrStage
	 * @static
	 * @param {Streams_Stream} $task
	 * @param {string} $data the raw composite
	 * @param {array} $scenario
	 * @param {string} $mode
	 * @param {string} $publisherId
	 * @return {Streams_Stream|null} null when handed to the node worker
	 */
	static function finishOrStage($task, $data, array $scenario, $mode, $publisherId)
	{
		if ($mode === 'hybrid') {
			// Hand the blending pass to node, which can stream partials from it.
			// The raw composite is stashed so node has something to send, and so
			// a node worker that never shows up leaves a usable picture rather
			// than nothing.
			$path = self::stashComposite($task, $data);
			$task->setAttribute(array(
				'stage' => 'harmonize',
				'progress' => 0.7,
				'compositePath' => $path,
				'prompt' => self::harmonizePrompt($scenario)
			));
			$task->changed($publisherId, false, 'Streams/task/progress');

			if (Q_Config::get('Games', 'photo', 'nodeWorker', true)) {
				return null;
			}
			// No node worker configured: do the pass here and lose the partial
			// frames. The animation survives that by design.
			$data = self::harmonize($data, $scenario);
		}

		$stream = self::saveImage($task, $data, $scenario);
		$task->setAttribute(array(
			'state' => 'completed',
			'progress' => 1,
			'imageStreamName' => $stream->name
		));
		$task->changed($publisherId, false, 'Streams/task/complete');
		return $stream;
	}

	/**
	 * Read the bytes behind a face stream's icon.
	 * @method faceData
	 * @static
	 * @return {string|null}
	 */
	static function faceData($faceStream)
	{
		return self::imageData($faceStream, Q_Config::get(
			'Q', 'images', 'Streams/invite/groupPhoto', 'defaultSize', '400'
		));
	}

	/**
	 * Read the bytes behind any image stream at a given size.
	 *
	 * Kept separate from faceData() because the right size differs by purpose: a
	 * face crop headed for a cutout call is fine at 400px, and the same 400px as
	 * the input to a whole-scene diffusion pass throws away most of what the
	 * model has to work with.
	 *
	 * @method imageData
	 * @static
	 * @param {Streams_Stream} $stream
	 * @param {string} $size e.g. '400' or '1000x'
	 * @return {string|null}
	 */
	static function imageData($stream, $size)
	{
		foreach (array($size . '.png', $size, '') as $candidate) {
			$url = $stream->iconUrl($candidate);
			if (!$url) {
				continue;
			}
			$path = Q_Uri::filenameFromUrl($url);
			if ($path and is_file($path)) {
				return file_get_contents($path);
			}
			if (Q_Valid::url($url)) {
				$data = Q_Utils::get($url, null, true);
				if ($data) {
					return $data;
				}
			}
		}
		return null;
	}

	/**
	 * Save the composite as a Streams/image related to the round.
	 * @method saveImage
	 * @static
	 * @return {Streams_Stream}
	 */
	static function saveImage($task, $data, array $scenario)
	{
		$publisherId = $task->publisherId;
		$roundStreamName = $task->getAttribute('roundStreamName');

		$stream = Streams::create($publisherId, $publisherId, 'Streams/image', array(
			'title' => Q::ifset($scenario, 'title', 'Group photo'),
			'attributes' => Q::json_encode(array(
				'scenarioId' => $task->getAttribute('scenarioId'),
				'roundStreamName' => $roundStreamName,
				'groupStreamName' => $task->getAttribute('groupStreamName'),
				'taskStreamName' => $task->name
			))
		), array(
			'relate' => array(
				'publisherId' => $publisherId,
				'streamName' => $roundStreamName,
				'type' => self::PHOTO,
				'weight' => time()
			),
			'skipAccess' => true
		));

		$subpath = Q_Utils::splitId($publisherId, 3, '/')
			. '/' . $stream->name . '/icon/' . time();
		$sizes = Q_Config::get('Games', 'photo', 'sizes', array('', '1000x', '400'));
		$save = array();
		foreach ($sizes as $size) {
			$save[$size] = $size;
		}
		$result = Q_Image::save(array(
			'data' => $data,
			'path' => 'Q/uploads/Streams',
			'subpath' => $subpath,
			'save' => $save,
			'skipAccess' => true
		));
		if (!empty($result)) {
			$url = $result[''];
			$stream->icon = Q_Valid::url($url) ? $url : '{{baseUrl}}/' . $url;
			$stream->save();
		}

		// The room finds out here. The image travels as a stream, not in the
		// message — a base64 composite is well past the 8191 bytes that
		// streams_message.instructions allows.
		$roundStream = Streams::fetchOne(null, $publisherId, $roundStreamName, true);
		$roundStream->post($publisherId, array(
			'type' => 'Games/round/photo',
			'content' => '',
			'instructions' => Q::json_encode(array(
				'groupStreamName' => $task->getAttribute('groupStreamName'),
				'imageStreamName' => $stream->name,
				'icon' => $stream->icon
			))
		), true);

		return $stream;
	}

	/**
	 * Write the raw composite somewhere node can pick it up.
	 * Also the fallback picture if no node worker ever arrives.
	 * @method stashComposite
	 * @static
	 * @return {string} absolute path
	 */
	static function stashComposite($task, $data)
	{
		$dir = Q_Config::get('Games', 'photo', 'stashDir',
			APP_FILES_DIR . DS . 'Games' . DS . 'composites');
		if (!is_dir($dir)) {
			Q_Utils::canWriteToPath($dir . DS, true, true);
		}
		$path = $dir . DS . Q_Utils::normalize($task->name) . '.png';
		file_put_contents($path, $data);
		return $path;
	}

	/**
	 * Finish a task whose last pass node just completed.
	 * Called from the node worker over Q/method, so the stream writing stays in
	 * one place rather than being duplicated in JavaScript.
	 * @method finishFromNode
	 * @static
	 * @return {Streams_Stream}
	 */
	static function finishFromNode($publisherId, $taskStreamName, $data)
	{
		$task = Streams::fetchOne(null, $publisherId, $taskStreamName, true);
		$scenario = self::scenario($task->getAttribute('scenarioId'));
		$stream = self::saveImage($task, $data, $scenario);

		$path = $task->getAttribute('compositePath');
		if ($path and is_file($path)) {
			@unlink($path);
		}
		$task->setAttribute(array(
			'state' => 'completed',
			'progress' => 1,
			'imageStreamName' => $stream->name
		));
		$task->clearAttribute('compositePath');
		$task->changed($publisherId, false, 'Streams/task/complete');
		return $stream;
	}

	/**
	 * Claim the next unassigned render task, or null.
	 *
	 * A conditional attribute write followed by a re-read: two workers racing
	 * leaves one finding 'assigned' and backing off. Coarser than a row lock,
	 * and adequate because a duplicate render costs money and a moment rather
	 * than correctness.
	 *
	 * @method claimTask
	 * @static
	 * @return {Streams_Stream|null}
	 */
	static function claimTask()
	{
		$rows = Streams_RelatedTo::select('*')->where(array(
			'type' => self::RENDER
		))->orderBy('weight', true)->limit(50)->fetchDbRows();

		foreach ($rows as $relation) {
			$task = Streams::fetchOne(
				null, $relation->fromPublisherId, $relation->fromStreamName
			);
			if (!$task or $task->getAttribute('state') !== 'unassigned') {
				continue;
			}
			$task->setAttribute('state', 'assigned');
			$task->changed($task->publisherId, false, 'Streams/task/progress');

			$fresh = Streams::fetchOne(
				null, $relation->fromPublisherId, $relation->fromStreamName
			);
			if ($fresh and $fresh->getAttribute('state') === 'assigned') {
				return $fresh;
			}
		}
		return null;
	}

	/**
	 * Mark a task failed. Back to unassigned while attempts remain, so a flaky
	 * provider gets another go without anyone intervening.
	 * @method failTask
	 * @static
	 */
	static function failTask($task, $message)
	{
		$attempts = (int)$task->getAttribute('attempts', 0) + 1;
		$max = (int)Q_Config::get('Games', 'photo', 'maxAttempts', 3);
		$task->setAttribute(array(
			'attempts' => $attempts,
			'state' => $attempts >= $max ? 'paused' : 'unassigned',
			'error' => substr($message, 0, 500)
		));
		$task->changed($task->publisherId, false, 'Streams/task/error');
	}

	/**
	 * Scenario config by id.
	 * @method scenario
	 * @static
	 * @return {array}
	 */
	static function scenario($scenarioId)
	{
		$scenarios = Q_Config::get('Games', 'games', 'fantasyPhoto', 'scenarios', array());
		if (isset($scenarios[$scenarioId])) {
			return $scenarios[$scenarioId] + array('id' => $scenarioId);
		}
		throw new Q_Exception_BadValue(array(
			'internal' => 'scenarioId',
			'problem' => "no scenario called $scenarioId"
		));
	}

	/**
	 * A scenario with enough slots, chosen deterministically so a reload doesn't
	 * change the scene.
	 * @method pickScenario
	 * @static
	 * @return {string}
	 */
	static function pickScenario($groupStreamName, $faceCount)
	{
		$scenarios = Q_Config::get('Games', 'games', 'fantasyPhoto', 'scenarios', array());
		$fits = array();
		foreach ($scenarios as $id => $scenario) {
			if (count(Q::ifset($scenario, 'slots', array())) >= $faceCount) {
				$fits[] = $id;
			}
		}
		if (!$fits) {
			// Nothing has enough slots. Take the roomiest — a scene missing one
			// person beats no scene.
			$best = null;
			$most = -1;
			foreach ($scenarios as $id => $scenario) {
				$n = count(Q::ifset($scenario, 'slots', array()));
				if ($n > $most) {
					$most = $n;
					$best = $id;
				}
			}
			if (!$best) {
				throw new Q_Exception_MissingConfig(array(
					'fieldpath' => "'Games/games/fantasyPhoto/scenarios'"
				));
			}
			return $best;
		}
		sort($fits);
		$index = hexdec(substr(hash('sha256', $groupStreamName), 0, 8)) % count($fits);
		return $fits[$index];
	}

	/**
	 * @method scenarioPath
	 * @static
	 * @return {string}
	 */
	static function scenarioPath(array $scenario)
	{
		$base = Q::ifset($scenario, 'base', '');
		if ($base and $base[0] === '/') {
			return $base;
		}
		return Q_Config::get('Games', 'photo', 'scenarioDir',
			APP_FILES_DIR . DS . 'Games' . DS . 'scenarios') . DS . $base;
	}

	/**
	 * Centre crop with a soft oval mask — the no-AI fallback. A photo booth
	 * rather than a cutout, which is the honest result of having no model.
	 * @method ovalCrop
	 * @static
	 * @return {string}
	 */
	static function ovalCrop($imageData)
	{
		$src = imagecreatefromstring($imageData);
		if (!$src) {
			return $imageData;
		}
		$w = imagesx($src);
		$h = imagesy($src);
		$side = min($w, $h);
		$out = imagecreatetruecolor($side, $side);
		imagealphablending($out, false);
		imagesavealpha($out, true);
		imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
		imagealphablending($out, true);
		imagecopy($out, $src, 0, 0,
			(int)(($w - $side) / 2), (int)(($h - $side) / 2), $side, $side);
		imagedestroy($src);

		$mask = imagecreatetruecolor($side, $side);
		imagealphablending($mask, false);
		imagesavealpha($mask, true);
		for ($y = 0; $y < $side; ++$y) {
			for ($x = 0; $x < $side; ++$x) {
				$dx = ($x - $side / 2) / ($side * 0.42);
				$dy = ($y - $side / 2) / ($side * 0.5);
				$d = $dx * $dx + $dy * $dy;
				$alpha = $d <= 1 ? 0 : (int)min(127, ($d - 1) * 400);
				$rgb = imagecolorat($out, $x, $y);
				imagesetpixel($mask, $x, $y, imagecolorallocatealpha(
					$mask, ($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF, $alpha
				));
			}
		}
		imagedestroy($out);
		ob_start();
		imagepng($mask);
		$data = ob_get_clean();
		imagedestroy($mask);
		return $data;
	}
}
