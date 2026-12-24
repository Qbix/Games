<?php

/**
 * The page a person's code opens when somebody scans it with a phone camera.
 *
 * GET Games/scan/:token  slot: content
 *
 * The page does not redeem the token. Redeeming completes the intent and
 * tells the other person's phone, and a link preview or a prefetch that did it
 * would announce a meeting nobody had. The Games/scan tool posts it when the
 * person taps, after logging in if they have to.
 *
 * @module Games
 */
function Games_scan_response_content()
{
	$user = Users::loggedInUser(false);
	$token = Q::ifset(Q_Dispatcher::uri(), 'token', null);
	if (!$token) {
		throw new Q_Exception_RequiredField(array('field' => 'token'));
	}
	$valid = false;
	$who = '';
	$intent = Users_Intent::fetch($token, false);
	if ($intent and $intent->isValid()) {
		$instructions = $intent->getAllInstructions();
		if (Q::ifset($instructions, 'scope', null) === 'person') {
			$valid = true;
			$who = Streams::displayName($instructions['userId'], array('short' => true, 'html' => false));
		}
	}
	Q_Response::addStylesheet('{{Games}}/css/Games/pages.css');
	Q_Response::setSlot('title', Games::textPlain(array('scan', 'Title'), 'Meet someone'));
	return Q::view('Games/content/scan.php', compact('token', 'valid', 'who'));
}
