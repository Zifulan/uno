<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db/Database.php';

session_start();

$roomCode = strtoupper(trim($_GET['room'] ?? ''));
if (!$roomCode) { header('Location: ' . BASE_URL . '/index.php'); exit; }

$room = Database::fetchOne('SELECT * FROM rooms WHERE code = ?', [$roomCode]);
if (!$room) { header('Location: ' . BASE_URL . '/index.php?error=notfound'); exit; }

// Redirect to game if already playing
if ($room['status'] === 'playing') {
    header('Location: ' . BASE_URL . '/game.php?room=' . $roomCode);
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

$isHost   = (bool)$myPlayer['is_host'];
$inviteUrl = BASE_URL . '/index.php?join=' . $roomCode;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>UNO Lobby · <?= htmlspecialchars($roomCode) ?></title>
    <link rel="stylesheet" href="css/style.css">
    <style>
        .lobby { max-width: 560px; margin: 60px auto; padding: 0 1rem; }
        .lobby-header { text-align: center; margin-bottom: 2rem; }
        .room-code-label { color: #a8c7a0; font-size: 0.85rem; margin-bottom: 0.25rem; }
        .room-code { font-size: 3.5rem; font-weight: 900; letter-spacing: 10px;
                     color: #FFD166; text-shadow: 2px 2px 0 #E63946; }
        .invite-row { display: flex; gap: 0.5rem; justify-content: center; margin-top: 0.75rem; }
        .invite-url { background: rgba(0,0,0,0.3); border: 1px solid rgba(255,255,255,0.15);
                      border-radius: 8px; padding: 0.5rem 0.9rem; color: #a8c7a0;
                      font-size: 0.8rem; word-break: break-all; flex: 1; }
        .btn-copy { background: rgba(255,209,102,0.2); border: 1px solid #FFD166;
                    color: #FFD166; padding: 0.5rem 1rem; border-radius: 8px;
                    cursor: pointer; font-size: 0.85rem; white-space: nowrap;
                    transition: background 0.2s; }
        .btn-copy:hover { background: rgba(255,209,102,0.35); }
        .btn-copy.copied { background: rgba(45,198,83,0.2); border-color: #2DC653; color: #2DC653; }

        .players-panel { background: rgba(255,255,255,0.07); border-radius: 16px;
                         padding: 1.5rem; margin-bottom: 1.5rem; }
        .players-panel h3 { color: #FFD166; margin: 0 0 1rem; font-size: 1rem; }
        .player-list { list-style: none; padding: 0; margin: 0; }
        .player-item { display: flex; align-items: center; gap: 0.75rem;
                       padding: 0.65rem 0; border-bottom: 1px solid rgba(255,255,255,0.08); }
        .player-item:last-child { border-bottom: none; }
        .player-avatar { width: 36px; height: 36px; border-radius: 50%;
                         display: flex; align-items: center; justify-content: center;
                         font-weight: 700; font-size: 1rem; background: #457B9D; color: #fff; }
        .player-name { flex: 1; color: #e8f5e9; font-size: 0.95rem; }
        .crown { font-size: 1rem; }
        .you-badge { background: rgba(255,209,102,0.2); border: 1px solid #FFD166;
                     color: #FFD166; font-size: 0.7rem; padding: 1px 7px; border-radius: 99px; }
        .btn-kick { background: rgba(230,57,70,0.2); border: 1px solid rgba(230,57,70,0.5);
                    color: #E63946; padding: 0.25rem 0.65rem; border-radius: 6px;
                    cursor: pointer; font-size: 0.75rem; }
        .btn-kick:hover { background: rgba(230,57,70,0.4); }

        .house-rules-panel { background: rgba(255,255,255,0.07); border-radius: 16px;
                             padding: 1.5rem; margin-bottom: 1.5rem; }
        .house-rules-panel h3 { color: #FFD166; margin: 0 0 1rem; font-size: 1rem; }
        .rule-row { display: flex; align-items: center; justify-content: space-between;
                    padding: 0.5rem 0; border-bottom: 1px solid rgba(255,255,255,0.06); }
        .rule-row:last-child { border-bottom: none; }
        .rule-label { color: #c8e6c9; font-size: 0.9rem; }
        .rule-desc  { color: #7a9e7a; font-size: 0.75rem; margin-top: 2px; }
        .toggle { position: relative; width: 44px; height: 24px; }
        .toggle input { opacity: 0; width: 0; height: 0; }
        .slider { position: absolute; cursor: pointer; inset: 0; background: rgba(255,255,255,0.15);
                  border-radius: 24px; transition: 0.3s; }
        .slider::before { content: ''; position: absolute; left: 3px; top: 3px;
                          width: 18px; height: 18px; background: #fff; border-radius: 50%;
                          transition: 0.3s; }
        .toggle input:checked + .slider { background: #2DC653; }
        .toggle input:checked + .slider::before { transform: translateX(20px); }

        .start-area { text-align: center; }
        .btn-start { background: linear-gradient(135deg, #2DC653, #1a7a32);
                     color: #fff; border: none; padding: 1rem 3rem; font-size: 1.1rem;
                     font-weight: 700; border-radius: 12px; cursor: pointer;
                     transition: all 0.2s; }
        .btn-start:not(:disabled):hover { transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(45,198,83,0.4); }
        .btn-start:disabled { opacity: 0.4; cursor: not-allowed; }
        .waiting-msg { color: #7a9e7a; font-size: 0.95rem; margin-top: 0.75rem; }
        .need-more { color: #a8c7a0; font-size: 0.8rem; margin-top: 0.5rem; }
    </style>
</head>
<body>
<div class="lobby">
    <div class="lobby-header">
        <div class="room-code-label">Room Code</div>
        <div class="room-code"><?= htmlspecialchars($roomCode) ?></div>
        <div class="invite-row">
            <div class="invite-url" id="invite-url"><?= htmlspecialchars($inviteUrl) ?></div>
            <button class="btn-copy" id="copy-btn" onclick="copyInvite()">Copy Link</button>
        </div>
    </div>

    <div class="players-panel">
        <h3>Players (<span id="player-count">…</span>/<span><?= MAX_PLAYERS ?></span>)</h3>
        <ul class="player-list" id="player-list">
            <li style="color:#7a9e7a;font-size:.85rem">Loading…</li>
        </ul>
    </div>

    <?php if ($isHost): ?>
    <div class="house-rules-panel" id="rules-panel">
        <h3>House Rules</h3>
        <div class="rule-row">
            <div>
                <div class="rule-label">Stack Draw Two</div>
                <div class="rule-desc">Counter Draw Two with another Draw Two.</div>
            </div>
            <label class="toggle">
                <input type="checkbox" id="rule-stack-draw-two">
                <span class="slider"></span>
            </label>
        </div>
        <div class="rule-row">
            <div>
                <div class="rule-label">Jump-In</div>
                <div class="rule-desc">Play an identical card out of turn.</div>
            </div>
            <label class="toggle">
                <input type="checkbox" id="rule-jump-in">
                <span class="slider"></span>
            </label>
        </div>
        <div class="rule-row">
            <div>
                <div class="rule-label">Seven-Zero</div>
                <div class="rule-desc">7 swaps hands; 0 rotates all hands.</div>
            </div>
            <label class="toggle">
                <input type="checkbox" id="rule-seven-zero">
                <span class="slider"></span>
            </label>
        </div>
    </div>
    <?php endif; ?>

    <div class="start-area">
        <?php if ($isHost): ?>
            <button class="btn-start" id="start-btn" onclick="startGame()" disabled>Start Game</button>
            <div class="need-more" id="need-more">Need at least <?= MIN_PLAYERS ?> players to start.</div>
        <?php else: ?>
            <div class="waiting-msg">Waiting for the host to start the game…</div>
        <?php endif; ?>
    </div>
</div>

<script>
const BASE_URL   = <?= json_encode(BASE_URL) ?>;
const MY_ID      = <?= json_encode((int)$myPlayerId) ?>;
const ROOM_CODE  = <?= json_encode($roomCode) ?>;
const IS_HOST    = <?= json_encode($isHost) ?>;
const MIN_PLAYERS = <?= MIN_PLAYERS ?>;
let pollTimer    = null;

async function poll() {
    try {
        const res  = await fetch(`${BASE_URL}/api.php?action=lobby_state`);
        const data = await res.json();
        if (!data.success) return;

        if (data.status === 'playing') {
            window.location.href = `${BASE_URL}/game.php?room=${ROOM_CODE}`;
            return;
        }

        // Update player list
        const players = data.players;
        document.getElementById('player-count').textContent = players.length;

        const ul = document.getElementById('player-list');
        ul.innerHTML = '';
        players.forEach(p => {
            const li = document.createElement('li');
            li.className = 'player-item';

            const initials = p.name.slice(0, 2).toUpperCase();
            const colors   = ['#E63946','#2DC653','#457B9D','#FFD166'];
            const color    = colors[p.seat_order % colors.length];

            li.innerHTML = `
                <div class="player-avatar" style="background:${color}">${initials}</div>
                <div class="player-name">
                    ${escHtml(p.name)}
                    ${p.is_host ? '<span class="crown" title="Host">👑</span>' : ''}
                    ${p.id === MY_ID ? '<span class="you-badge">You</span>' : ''}
                </div>
                ${IS_HOST && p.id !== MY_ID
                    ? `<button class="btn-kick" onclick="kickPlayer(${p.id})">Kick</button>`
                    : ''}
            `;
            ul.appendChild(li);
        });

        // Update start button
        if (IS_HOST) {
            const startBtn  = document.getElementById('start-btn');
            const needMore  = document.getElementById('need-more');
            const canStart  = players.length >= MIN_PLAYERS;
            startBtn.disabled = !canStart;
            needMore.style.display = canStart ? 'none' : 'block';
        }
    } catch (e) { /* ignore transient errors */ }
}

async function startGame() {
    const stackDraw = document.getElementById('rule-stack-draw-two')?.checked ?? false;
    const jumpIn    = document.getElementById('rule-jump-in')?.checked ?? false;
    const sevenZero = document.getElementById('rule-seven-zero')?.checked ?? false;

    const res  = await fetch(`${BASE_URL}/api.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'start_game',
            stack_draw_two: stackDraw,
            jump_in:        jumpIn,
            seven_zero:     sevenZero,
        })
    });
    const data = await res.json();
    if (data.success) {
        window.location.href = `${BASE_URL}/game.php?room=${ROOM_CODE}`;
    } else {
        alert(data.error || 'Could not start game.');
    }
}

async function kickPlayer(id) {
    if (!confirm('Kick this player?')) return;
    const res  = await fetch(`${BASE_URL}/api.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'kick_player', target_player_id: id })
    });
    const data = await res.json();
    if (!data.success) alert(data.error);
}

async function copyInvite() {
    const url = document.getElementById('invite-url').textContent;
    try {
        await navigator.clipboard.writeText(url);
        const btn = document.getElementById('copy-btn');
        btn.textContent = 'Copied!';
        btn.classList.add('copied');
        setTimeout(() => { btn.textContent = 'Copy Link'; btn.classList.remove('copied'); }, 2000);
    } catch (e) {
        alert('Copy failed. URL: ' + url);
    }
}

function escHtml(str) {
    return str.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
              .replace(/"/g,'&quot;').replace(/'/g,'&#039;');
}

// Send ping every 10s
setInterval(async () => {
    await fetch(`${BASE_URL}/api.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'ping' })
    });
}, 10000);

// Poll every 2s
poll();
setInterval(poll, 2000);
</script>
</body>
</html>
