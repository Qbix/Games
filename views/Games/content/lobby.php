<?php
/**
 * View for the game lobby — the games that have tables, or one game's tables.
 *
 * Variables: $games (table games), $rounds (round games), $communityId,
 * and optionally $gameId and $lobby
 */
?>
<div id="content" class="Games_lobbyPage">
	<?php if (empty($gameId)): ?>
	<h1 class="Games_lobbyPage_title"><?php echo Games::text(array('lobby', 'PickGame'), 'Pick a game') ?></h1>
	<?php if ($games): ?>
	<div class="Games_lobbyPage_gameList">
		<?php foreach ($games as $id => $cfg): ?>
		<a href="<?php echo Games::url('lobby', array('gameId' => $id)) ?>" class="Games_lobbyPage_gameCard Q_button">
			<?php echo htmlspecialchars(Q::ifset($cfg, 'title', $id)) ?>
		</a>
		<?php endforeach; ?>
	</div>
	<?php else: ?>
	<p class="Games_lobbyPage_empty"><?php echo Games::text(array('lobby', 'NoTableGames'), 'No table games are installed on this site.') ?></p>
	<?php endif; ?>
	<?php if ($rounds): ?>
	<p class="Games_lobbyPage_rounds">
		<?php echo Games::text(array('lobby', 'RoundGames'), 'Played at events, from the event page:') ?>
		<?php echo htmlspecialchars(implode(', ', array_map(function ($cfg) { return Q::ifset($cfg, 'title', ''); }, array_values($rounds)))) ?>
	</p>
	<?php endif; ?>

	<?php elseif (isset($rounds[$gameId])): ?>
	<h1 class="Games_lobbyPage_title"><?php echo htmlspecialchars(Q::ifset($rounds, $gameId, 'title', $gameId)) ?></h1>
	<p class="Games_lobbyPage_rounds"><?php echo Games::text(array('lobby', 'PlayedAtEvents'), 'This game is played in rounds at an event. The organizer opens a round from the Games card on the event page.') ?></p>

	<?php else: ?>
	<h1 class="Games_lobbyPage_title"><?php echo htmlspecialchars(Q::ifset($games, $gameId, 'title', $gameId)) ?></h1>
	<?php echo Q::tool('Games/lobby', array('gameId' => $gameId)) ?>
	<?php endif; ?>
</div>
