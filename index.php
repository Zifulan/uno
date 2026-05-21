<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db/Database.php';

// Initialize DB on first load
try {
    $pdo = Database::getInstance();
    $pdo->exec("SELECT 1 FROM rooms LIMIT 1");
} catch (PDOException $e) {
    $schema = file_get_contents(__DIR__ . '/db/schema.sql');
    $stmts  = array_filter(array_map('trim', explode(';', $schema)), fn($s) => $s !== '');
    foreach ($stmts as $sql) {
        try { $pdo->exec($sql); } catch (PDOException $ignore) {}
    }
}

session_start();

$joinCode = htmlspecialchars(strtoupper(trim($_GET['join'] ?? '')), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>UNO Online</title>
    <link rel="stylesheet" href="css/style.css">
    <style>
        .landing { max-width: 480px; margin: 80px auto; padding: 0 1rem; }
        .uno-logo { font-size: 5rem; font-weight: 900; letter-spacing: -2px;
                    color: #FFD166; text-shadow: 4px 4px 0 #E63946; text-align: center;
                    margin-bottom: 0.25rem; }
        .tagline { text-align: center; color: #a8c7a0; margin-bottom: 2rem; font-size: 1rem; }
        .card-panel { background: rgba(255,255,255,0.07); border-radius: 16px;
                      padding: 2rem; margin-bottom: 1.5rem; }
        .card-panel h2 { color: #FFD166; margin: 0 0 1.25rem; font-size: 1.2rem; }
        .form-group { margin-bottom: 1rem; }
        .form-group label { display: block; color: #c8e6c9; font-size: 0.85rem;
                            margin-bottom: 0.35rem; }
        .form-group input { width: 100%; padding: 0.7rem 1rem; border-radius: 8px;
                            border: 2px solid rgba(255,255,255,0.15); background: rgba(0,0,0,0.3);
                            color: #fff; font-size: 1rem; box-sizing: border-box; }
        .form-group input:focus { outline: none; border-color: #FFD166; }
        .form-group input.code-input { text-transform: uppercase; letter-spacing: 4px;
                                       font-size: 1.3rem; text-align: center; }
        .btn { width: 100%; padding: 0.9rem; border: none; border-radius: 10px;
               font-size: 1rem; font-weight: 700; cursor: pointer; transition: all 0.2s; }
        .btn-create { background: linear-gradient(135deg, #E63946, #c1121f);
                      color: #fff; margin-top: 0.5rem; }
        .btn-create:hover { transform: translateY(-1px); box-shadow: 0 4px 16px rgba(230,57,70,0.5); }
        .btn-join { background: linear-gradient(135deg, #457B9D, #1d3557);
                    color: #fff; margin-top: 0.5rem; }
        .btn-join:hover { transform: translateY(-1px); box-shadow: 0 4px 16px rgba(69,123,157,0.5); }
        .divider { display: flex; align-items: center; gap: 1rem; color: #666; margin: 1.5rem 0; }
        .divider::before, .divider::after { content: ''; flex: 1; height: 1px;
                                             background: rgba(255,255,255,0.1); }
        #error-msg { color: #E63946; background: rgba(230,57,70,0.1); border: 1px solid rgba(230,57,70,0.3);
                     border-radius: 8px; padding: 0.75rem 1rem; margin-bottom: 1rem;
                     display: none; font-size: 0.9rem; }
    </style>
</head>
<body>
<div class="landing">
    <div class="uno-logo">UNO</div>
    <p class="tagline">Online Multiplayer · Up to 4 Players</p>

    <div id="error-msg"></div>

    <div class="card-panel">
        <h2>Create a Game</h2>
        <div class="form-group">
            <label for="create-name">Your Display Name</label>
            <input type="text" id="create-name" maxlength="32" placeholder="e.g. Alice" autocomplete="off">
        </div>
        <button class="btn btn-create" onclick="createRoom()">Create Game</button>
    </div>

    <div class="divider">or</div>

    <div class="card-panel">
        <h2>Join a Game</h2>
        <div class="form-group">
            <label for="join-name">Your Display Name</label>
            <input type="text" id="join-name" maxlength="32" placeholder="e.g. Bob" autocomplete="off">
        </div>
        <div class="form-group">
            <label for="join-code">Room Code</label>
            <input type="text" id="join-code" class="code-input" maxlength="6"
                   placeholder="A3X9KQ" value="<?= $joinCode ?>" autocomplete="off">
        </div>
        <button class="btn btn-join" onclick="joinRoom()">Join Game</button>
    </div>
</div>

<script>
const BASE_URL = <?= json_encode(BASE_URL) ?>;

function showError(msg) {
    const el = document.getElementById('error-msg');
    el.textContent = msg;
    el.style.display = 'block';
}

async function createRoom() {
    const name = document.getElementById('create-name').value.trim();
    if (!name) { showError('Please enter a display name.'); return; }

    const res  = await fetch(`${BASE_URL}/api.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'create_room', name })
    });
    const data = await res.json();
    if (data.success) {
        window.location.href = `${BASE_URL}/lobby.php?room=${data.room_code}`;
    } else {
        showError(data.error || 'Failed to create room.');
    }
}

async function joinRoom() {
    const name = document.getElementById('join-name').value.trim();
    const code = document.getElementById('join-code').value.trim().toUpperCase();
    if (!name) { showError('Please enter a display name.'); return; }
    if (code.length !== 6) { showError('Room code must be 6 characters.'); return; }

    const res  = await fetch(`${BASE_URL}/api.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'join_room', name, code })
    });
    const data = await res.json();
    if (data.success) {
        window.location.href = `${BASE_URL}/lobby.php?room=${data.room_code}`;
    } else {
        showError(data.error || 'Failed to join room.');
    }
}

// Allow Enter key submission
document.addEventListener('keydown', e => {
    if (e.key === 'Enter') {
        const active = document.activeElement;
        if (active && (active.id === 'create-name')) createRoom();
        else if (active && (active.id === 'join-name' || active.id === 'join-code')) joinRoom();
    }
});

// Auto-uppercase code input
document.getElementById('join-code').addEventListener('input', function() {
    this.value = this.value.toUpperCase();
});
</script>
</body>
</html>
