<?php
/**
 * @module Games
 */
/**
 * The optional blockchain side of a contest.
 *
 * Everything in the Games plugin runs in PHP and Streams and needs no chain.
 * A tournament may additionally name a ContestContract, and then this class
 * reads it through Users_Web3 to import pledges and cross-check results.
 *
 * Read-only, deliberately. Nothing here submits a transaction and nothing here
 * accepts a client's word that one happened — if a pledge exists on chain, we
 * find it by reading the contract, not by being told. Writing to the contract
 * is the organizer's business, done from a wallet, not from a web request.
 *
 * Every method returns null when the tournament isn't linked, so callers can
 * ignore the distinction:
 *
 *     $onChain = Games_Contest::pledges($tournament);   // null if off-chain
 *     if ($onChain) { ... }
 *
 * @class Games_Contest
 * @abstract
 */
abstract class Games_Contest
{
	/**
	 * Whether this tournament is mirrored by a contract.
	 * @method linked
	 * @static
	 * @param {Games_Tournament} $tournament
	 * @return {boolean}
	 */
	static function linked($tournament)
	{
		return (bool)($tournament->contract and $tournament->appId);
	}

	/**
	 * A cached view call on the contest contract.
	 *
	 * Users_Web3 caches by (chainId, contract, method, params), so calling this
	 * on a page render is fine — the RPC is hit once per cacheDuration, not
	 * once per visitor.
	 *
	 * @method read
	 * @static
	 * @param {Games_Tournament} $tournament
	 * @param {string} $methodName
	 * @param {array} [$params=array()]
	 * @param {integer} [$cacheDuration=null] seconds; null uses the app default
	 * @return {mixed|null} null if not linked, or if the call fails
	 */
	static function read($tournament, $methodName, $params = array(), $cacheDuration = null)
	{
		if (!self::linked($tournament)) {
			return null;
		}
		$abi = Q_Config::get('Games', 'tournament', 'contest', 'abi', 'ContestContract');
		try {
			return Users_Web3::execute(
				$abi,
				$tournament->contract,
				$methodName,
				$params,
				$tournament->appId,
				true,
				$cacheDuration
			);
		} catch (Exception $e) {
			// A contest that runs off-chain must not break because an RPC is
			// down. Log and return null; the caller falls back to our own state.
			Q::log("Games_Contest::read $methodName failed on "
				. "{$tournament->contract}: " . $e->getMessage());
			return null;
		}
	}

	/**
	 * The contract's current stage index, if it has one.
	 * @method stage
	 * @static
	 * @return {integer|null}
	 */
	static function stage($tournament)
	{
		$result = self::read($tournament, 'currentStage', array(
			$tournament->contestId
		), 60);
		return isset($result) ? (int)Users_Web3::adjustValue($result) : null;
	}

	/**
	 * Import pledges from the contract into games_pledge.
	 *
	 * This is how weight is established for an on-chain contest: read who
	 * pledged and how much, map wallets to Qbix users, and write the rows. A
	 * pledger with no linked wallet is skipped rather than guessed at — they
	 * can link one and be picked up on the next sync.
	 *
	 * Delegation set through the contract overwrites whatever delegation was
	 * set here. The contract is the record for anything the contract knows
	 * about; we keep our own only for the parts it doesn't.
	 *
	 * @method syncPledges
	 * @static
	 * @param {Games_Tournament} $tournament
	 * @return {array|null} array('imported' => int, 'skipped' => array of addresses)
	 */
	static function syncPledges($tournament)
	{
		if (!self::linked($tournament)) {
			return null;
		}
		$rows = self::read($tournament, 'pledges', array($tournament->contestId), 300);
		if (!is_array($rows)) {
			return array('imported' => 0, 'skipped' => array());
		}

		$decimals = (int)Q_Config::get(
			'Games', 'tournament', 'contest', 'decimals', 18
		);
		$divisor = pow(10, $decimals);

		$imported = 0;
		$skipped = array();
		foreach ($rows as $row) {
			$address = Q::ifset($row, 'pledger', Q::ifset($row, 0, null));
			$raw = Q::ifset($row, 'weight', Q::ifset($row, 1, null));
			if (!$address or !isset($raw)) {
				continue;
			}
			$userId = Users_Web3::getUserIdByWallet($address);
			if (!$userId) {
				$skipped[] = $address;
				continue;
			}
			// Scale down to a human unit here rather than carrying base units
			// around. A contest pool is a quantity people compare and rank by,
			// not a balance we transfer, so precision beyond four decimals buys
			// nothing and costs a special-cased column type everywhere.
			$amount = (float)Users_Web3::adjustValue($raw) / $divisor;

			$pledge = new Games_Pledge();
			$pledge->publisherId = $tournament->publisherId;
			$pledge->streamName = $tournament->streamName;
			$pledge->userId = $userId;
			$pledge->retrieve();
			if ($pledge->state === 'revoked') {
				continue; // the contract already reflects a revoke; leave it
			}
			$pledge->amount = $amount;
			$pledge->weight = self::weightFor($tournament, $amount);
			$pledge->address = $address;

			$delegate = Q::ifset($row, 'delegatedTo', null);
			if ($delegate) {
				$delegateUserId = Users_Web3::getUserIdByWallet($delegate);
				if ($delegateUserId) {
					$pledge->delegatedTo = $delegateUserId;
					$pledge->state = 'delegated';
				}
			} else if (!$pledge->delegatedTo) {
				$pledge->state = 'pledged';
			}
			$pledge->save(true);
			++$imported;
		}
		return compact('imported', 'skipped');
	}

	/**
	 * Voting weight for a pledged amount. Linear by default; quadratic makes
	 * buying a contest outright expensive, which matters when you can't rely on
	 * the large pledgers being mutually distrusting.
	 * @method weightFor
	 * @static
	 * @return {float}
	 */
	static function weightFor($tournament, $amount)
	{
		$curve = Q_Config::get('Games', 'tournament', 'weightCurve', 'linear');
		return $curve === 'quadratic' ? sqrt((float)$amount) : (float)$amount;
	}

	/**
	 * Compare our advancement decision against the contract's.
	 *
	 * Worth running after a stage settles on both sides. A disagreement is not
	 * automatically resolved in either direction — an off-chain judging bug and
	 * an on-chain one look identical from here, and quietly overwriting one
	 * with the other destroys the evidence. Surface it to the organizer.
	 *
	 * @method compareWinners
	 * @static
	 * @param {Games_Tournament} $tournament
	 * @param {integer} $ordinal
	 * @param {array} $advance entrantIds we advanced
	 * @return {array|null} array('agree' => bool, 'onChain' => array, 'ours' => array)
	 */
	static function compareWinners($tournament, $ordinal, array $advance)
	{
		$addresses = self::read($tournament, 'winners', array(
			$tournament->contestId, $ordinal
		), 300);
		if (!is_array($addresses)) {
			return null;
		}
		$onChain = array();
		foreach ($addresses as $address) {
			$userId = Users_Web3::getUserIdByWallet($address);
			$onChain[] = $userId ? $userId : $address;
		}
		$ours = array_values($advance);
		sort($onChain);
		sort($ours);
		return array(
			'agree' => $onChain === $ours,
			'onChain' => $onChain,
			'ours' => $ours
		);
	}

	/**
	 * The wallet a user would pledge from, if they've linked one.
	 * @method walletOf
	 * @static
	 * @return {string|null}
	 */
	static function walletOf($userId)
	{
		try {
			return Users_Web3::getWalletByUserId($userId, false);
		} catch (Exception $e) {
			return null;
		}
	}
}
