<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db/Database.php';

session_start();

$roomCode = strtoupper(trim($_GET['room'] ?? ''));
if (!$roomCode) { header('Location: ' . BASE_URL . '/index.php'); exit; }

$room = Database::fetchOne('SELECT * FROM rooms WHERE code = ?', [$roomCode]);
if (!$room || $room['status'] === 'waiting') {
    header('Location: ' . BASE_URL . '/lobby.php?room=' . $roomCode);
    exit;
}

$myPlayerId = $_SESSION['player_id'] ?? null;
$myPlayer   = $myPlayerId
    ? Database::fetchOne('SELECT * FROM players WHERE id = ? AND room_id = ?', [$myPlayerId, (int)$room['id']])
    : null;

if (!$myPlayer) {
    header('Location: ' . BASE_URL . '/index.php?join=' . $roomCode);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>UNO · <?= htmlspecialchars($roomCode) ?></title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body class="game-body">

<!-- Toast notification -->
<div id="toast" class="toast"></div>

<!-- Color picker modal -->
<div id="color-modal" class="modal-overlay" style="display:none">
    <div class="modal-box">
        <h3>Choose a Color</h3>
        <div class="color-buttons">
            <button class="color-btn red"    onclick="pickColor('red')">Red</button>
            <button class="color-btn green"  onclick="pickColor('green')">Green</button>
            <button class="color-btn blue"   onclick="pickColor('blue')">Blue</button>
            <button class="color-btn yellow" onclick="pickColor('yellow')">Yellow</button>
        </div>
    </div>
</div>

<!-- Swap hand modal (Seven rule) -->
<div id="swap-modal" class="modal-overlay" style="display:none">
    <div class="modal-box">
        <h3>Swap Hands With…</h3>
        <div id="swap-player-list" class="swap-list"></div>
        <button class="btn-action btn-secondary" onclick="closeSwapModal()">Cancel</button>
    </div>
</div>

<!-- Win overlay -->
<div id="win-overlay" class="win-overlay" style="display:none">
    <div class="win-box">
        <div class="win-title" id="win-title">🎉 UNO Winner!</div>
        <div id="win-scores" class="win-scores"></div>
        <div id="play-again-area"></div>
    </div>
</div>

<!-- Main layout -->
<div class="game-layout">

    <!-- Top bar: other players -->
    <div class="player-bar" id="player-bar"></div>

    <!-- Center: game area -->
    <div class="game-center">
        <div class="direction-indicator" id="direction-indicator" title="Direction of play">↻</div>

        <div class="pile-area">
            <!-- Draw pile -->
            <div class="draw-pile-wrap" id="draw-pile-wrap" onclick="drawCard()">
                <div class="card card-back" id="draw-pile-card">
                    <div class="card-back-design">UNO</div>
                </div>
                <div class="pile-count" id="draw-count">…</div>
            </div>

            <!-- Top of discard -->
            <div class="discard-pile-wrap">
                <div class="card" id="top-discard-card"></div>
                <div class="color-ring" id="color-ring"></div>
            </div>
        </div>

        <!-- Action buttons -->
        <div class="action-buttons" id="action-buttons">
            <button class="btn-action btn-primary"   id="btn-pass"       onclick="passAfterDraw()"  style="display:none">Pass Turn</button>
            <button class="btn-action btn-warning"   id="btn-uno"        onclick="sayUno()"         style="display:none">Say UNO!</button>
            <button class="btn-action btn-danger"    id="btn-catch-uno"  onclick="catchUno()"       style="display:none">Catch UNO! (<span id="catch-countdown">5</span>s)</button>
            <button class="btn-action btn-danger"    id="btn-challenge"  onclick="challengeWD4()"   style="display:none">Challenge Draw 4</button>
            <button class="btn-action btn-secondary" id="btn-accept-w4"  onclick="acceptWD4()"      style="display:none">Accept Draw 4</button>
        </div>
    </div>

    <!-- My hand -->
    <div class="my-hand-area">
        <div class="my-hand" id="my-hand"></div>
    </div>

</div>

<!-- Server-injected constants consumed by game.js -->
<script>
const BASE_URL  = <?= json_encode(BASE_URL) ?>;
const MY_ID     = <?= (int)$myPlayerId ?>;
const ROOM_CODE = <?= json_encode($roomCode) ?>;
const IS_HOST   = <?= json_encode((bool)$myPlayer['is_host']) ?>;
</script>
<script src="js/game.js"></script>
</body>
</html>
