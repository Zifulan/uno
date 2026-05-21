<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db/Database.php';
require_once __DIR__ . '/engine/Card.php';
require_once __DIR__ . '/engine/Deck.php';
require_once __DIR__ . '/engine/Player.php';
require_once __DIR__ . '/engine/Rules.php';
require_once __DIR__ . '/engine/Game.php';

session_start();
header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');

// Initialize DB if needed
try {
    $pdo = Database::getInstance();
    $pdo->exec("SELECT 1 FROM rooms LIMIT 1");
} catch (PDOException $e) {
    // Tables don't exist yet — run init
    $schema = file_get_contents(__DIR__ . '/db/schema.sql');
    $stmts  = array_filter(array_map('trim', explode(';', $schema)), fn($s) => $s !== '');
    foreach ($stmts as $sql) {
        try { $pdo->exec($sql); } catch (PDOException $ignore) {}
    }
}

// ─── Rate limiting for state polls ──────────────────────────────────────────
$action = $_GET['action'] ?? $_POST['action'] ?? '';
if ($action === 'state') {
    $key     = 'rl_state_' . session_id();
    $now     = microtime(true);
    $lastReq = $_SESSION[$key] ?? 0;
    if ($now - $lastReq < 0.5) { // 2 req/s = 0.5s minimum interval
        http_response_code(429);
        echo json_encode(['success' => false, 'error' => 'Rate limited']);
        exit;
    }
    $_SESSION[$key] = $now;
}

// ─── Identify current player ─────────────────────────────────────────────────
$myPlayerId = $_SESSION['player_id'] ?? null;
$myRoomCode = $_SESSION['room_code'] ?? null;

function jsonOk(array $data = []): void {
    echo json_encode(array_merge(['success' => true], $data));
    exit;
}

function jsonErr(string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $msg]);
    exit;
}

function requirePlayer(): int {
    global $myPlayerId;
    if (!$myPlayerId) jsonErr('Not authenticated.', 401);
    return (int)$myPlayerId;
}

function requireRoom(): array {
    global $myRoomCode;
    if (!$myRoomCode) jsonErr('No room in session.', 401);
    $room = Database::fetchOne('SELECT * FROM rooms WHERE code = ?', [$myRoomCode]);
    if (!$room) jsonErr('Room not found.', 404);
    return $room;
}

function requireGame(): Game {
    $room = requireRoom();
    return new Game((int)$room['id']);
}

// ─── Router ──────────────────────────────────────────────────────────────────
$method = $_SERVER['REQUEST_METHOD'];
$body   = json_decode(file_get_contents('php://input'), true) ?? [];

// Allow action in GET params or POST body
if (!$action && isset($body['action'])) $action = $body['action'];

try {
    switch ($action) {

        // ── Create Room ─────────────────────────────────────────────────────
        case 'create_room': {
            $name = trim($body['name'] ?? '');
            if (strlen($name) < 1 || strlen($name) > 32) {
                jsonErr('Display name must be 1–32 characters.');
            }

            $code = '';
            $attempts = 0;
            do {
                $code = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
                $existing = Database::fetchOne('SELECT id FROM rooms WHERE code = ?', [$code]);
                $attempts++;
            } while ($existing && $attempts < 10);

            Database::beginTransaction();
            try {
                Database::query(
                    'INSERT INTO rooms (code, status, house_rules) VALUES (?, ?, ?)',
                    [$code, 'waiting', '{}']
                );
                $roomId = (int)Database::lastInsertId();

                $sessionId = session_id();
                Database::query(
                    'INSERT INTO players (room_id, session_id, display_name, seat_order, is_host)
                     VALUES (?, ?, ?, 0, 1)',
                    [$roomId, $sessionId, $name]
                );
                $playerId = (int)Database::lastInsertId();

                Database::query('UPDATE rooms SET host_player_id = ? WHERE id = ?', [$playerId, $roomId]);
                Database::commit();
            } catch (Throwable $e) {
                Database::rollback();
                throw $e;
            }

            session_regenerate_id(true);
            $_SESSION['player_id']    = $playerId;
            $_SESSION['room_code']    = $code;
            $_SESSION['display_name'] = $name;

            jsonOk(['room_code' => $code, 'player_id' => $playerId]);
        }

        // ── Join Room ────────────────────────────────────────────────────────
        case 'join_room': {
            $name = trim($body['name'] ?? '');
            $code = strtoupper(trim($body['code'] ?? ''));

            if (strlen($name) < 1 || strlen($name) > 32) jsonErr('Display name must be 1–32 characters.');
            if (strlen($code) !== 6) jsonErr('Invalid room code.');

            $room = Database::fetchOne('SELECT * FROM rooms WHERE code = ?', [$code]);
            if (!$room) jsonErr('Room not found.');
            if ($room['status'] !== 'waiting') jsonErr('Game already started.');

            $players = Database::fetchAll('SELECT * FROM players WHERE room_id = ?', [(int)$room['id']]);

            // Allow rejoin by session
            $sessionId    = session_id();
            $existingPlayer = null;
            foreach ($players as $p) {
                if ($p['session_id'] === $sessionId) { $existingPlayer = $p; break; }
            }

            if ($existingPlayer) {
                $_SESSION['player_id']    = (int)$existingPlayer['id'];
                $_SESSION['room_code']    = $code;
                $_SESSION['display_name'] = $existingPlayer['display_name'];
                jsonOk(['room_code' => $code, 'player_id' => (int)$existingPlayer['id'], 'rejoined' => true]);
            }

            if (count($players) >= MAX_PLAYERS) jsonErr('Room is full.');

            // Check for duplicate name
            foreach ($players as $p) {
                if (strtolower($p['display_name']) === strtolower($name)) {
                    jsonErr('That name is already taken in this room.');
                }
            }

            $seatOrder = count($players);
            Database::query(
                'INSERT INTO players (room_id, session_id, display_name, seat_order, is_host) VALUES (?, ?, ?, ?, 0)',
                [(int)$room['id'], $sessionId, $name, $seatOrder]
            );
            $playerId = (int)Database::lastInsertId();

            session_regenerate_id(true);
            $_SESSION['player_id']    = $playerId;
            $_SESSION['room_code']    = $code;
            $_SESSION['display_name'] = $name;

            jsonOk(['room_code' => $code, 'player_id' => $playerId]);
        }

        // ── Lobby State ──────────────────────────────────────────────────────
        case 'lobby_state': {
            $room    = requireRoom();
            $players = Database::fetchAll(
                'SELECT id, display_name, seat_order, is_host, last_seen_at FROM players
                 WHERE room_id = ? ORDER BY seat_order ASC',
                [(int)$room['id']]
            );
            $myId = requirePlayer();
            jsonOk([
                'room_code'  => $room['code'],
                'status'     => $room['status'],
                'host_id'    => (int)$room['host_player_id'],
                'my_id'      => $myId,
                'house_rules'=> json_decode($room['house_rules'] ?? '{}', true) ?? [],
                'players'    => array_map(fn($p) => [
                    'id'   => (int)$p['id'],
                    'name' => $p['display_name'],
                    'is_host' => (bool)$p['is_host'],
                    'seat_order' => (int)$p['seat_order'],
                ], $players),
            ]);
        }

        // ── Start Game ───────────────────────────────────────────────────────
        case 'start_game': {
            $playerId = requirePlayer();
            $room     = requireRoom();

            if ((int)$room['host_player_id'] !== $playerId) jsonErr('Only the host can start the game.');
            if ($room['status'] !== 'waiting') jsonErr('Game already started.');

            $houseRules = [
                'stack_draw_two' => (bool)($body['stack_draw_two'] ?? false),
                'jump_in'        => (bool)($body['jump_in']        ?? false),
                'seven_zero'     => (bool)($body['seven_zero']     ?? false),
            ];

            Game::start((int)$room['id'], $houseRules);
            jsonOk();
        }

        // ── Game State ───────────────────────────────────────────────────────
        case 'state': {
            $playerId = requirePlayer();
            $room     = requireRoom();
            if ($room['status'] === 'waiting') {
                jsonOk(['status' => 'waiting']);
            }
            $game = new Game((int)$room['id']);
            $game->checkAfkTimeout();
            jsonOk(['state' => $game->getStateForPlayer($playerId)]);
        }

        // ── Play a Card ──────────────────────────────────────────────────────
        case 'play': {
            $playerId    = requirePlayer();
            $cardId      = $body['card_id'] ?? '';
            $chosenColor = $body['chosen_color'] ?? null;
            if (!$cardId) jsonErr('card_id required.');

            $game = requireGame();
            $result = $game->playCard($playerId, $cardId, $chosenColor);
            jsonOk(['state' => $game->getStateForPlayer($playerId)]);
        }

        // ── Draw a Card ──────────────────────────────────────────────────────
        case 'draw': {
            $playerId = requirePlayer();
            $game     = requireGame();
            $result   = $game->drawCard($playerId);
            jsonOk(array_merge($result, ['state' => $game->getStateForPlayer($playerId)]));
        }

        // ── Pass after drawing ───────────────────────────────────────────────
        case 'pass': {
            $playerId = requirePlayer();
            $game     = requireGame();
            $game->passAfterDraw($playerId);
            jsonOk(['state' => $game->getStateForPlayer($playerId)]);
        }

        // ── Choose Color (for starting Wild) ────────────────────────────────
        case 'choose_color': {
            $playerId = requirePlayer();
            $color    = $body['color'] ?? '';
            $game     = requireGame();
            $game->chooseColor($playerId, $color);
            jsonOk(['state' => $game->getStateForPlayer($playerId)]);
        }

        // ── Say UNO ──────────────────────────────────────────────────────────
        case 'say_uno': {
            $playerId = requirePlayer();
            $game     = requireGame();
            $game->sayUno($playerId);
            jsonOk(['state' => $game->getStateForPlayer($playerId)]);
        }

        // ── Catch UNO ────────────────────────────────────────────────────────
        case 'catch_uno': {
            $playerId = requirePlayer();
            $targetId = (int)($body['target_player_id'] ?? 0);
            if (!$targetId) jsonErr('target_player_id required.');
            $game = requireGame();
            $game->catchUno($playerId, $targetId);
            jsonOk(['state' => $game->getStateForPlayer($playerId)]);
        }

        // ── Challenge Wild Draw Four ─────────────────────────────────────────
        case 'challenge_w4': {
            $playerId = requirePlayer();
            $game     = requireGame();
            $result   = $game->challengeWildDrawFour($playerId);
            jsonOk(array_merge($result, ['state' => $game->getStateForPlayer($playerId)]));
        }

        // ── Accept Wild Draw Four (no challenge) ─────────────────────────────
        case 'accept_w4': {
            $playerId = requirePlayer();
            $game     = requireGame();
            $game->acceptWildDrawFour($playerId);
            jsonOk(['state' => $game->getStateForPlayer($playerId)]);
        }

        // ── Jump In (house rule) ─────────────────────────────────────────────
        case 'jump_in': {
            $playerId = requirePlayer();
            $cardId   = $body['card_id'] ?? '';
            if (!$cardId) jsonErr('card_id required.');
            $game = requireGame();
            $game->jumpIn($playerId, $cardId);
            jsonOk(['state' => $game->getStateForPlayer($playerId)]);
        }

        // ── Swap Hand (Seven rule) ────────────────────────────────────────────
        case 'swap_hand': {
            $playerId = requirePlayer();
            $targetId = (int)($body['target_player_id'] ?? 0);
            if (!$targetId) jsonErr('target_player_id required.');
            $game = requireGame();
            $game->swapHand($playerId, $targetId);
            jsonOk(['state' => $game->getStateForPlayer($playerId)]);
        }

        // ── Kick Player ───────────────────────────────────────────────────────
        case 'kick_player': {
            $hostId   = requirePlayer();
            $targetId = (int)($body['target_player_id'] ?? 0);
            $room     = requireRoom();

            if ((int)$room['host_player_id'] !== $hostId) jsonErr('Only the host can kick players.');
            if ($room['status'] !== 'waiting') jsonErr('Cannot kick after game starts.');
            if (!$targetId || $targetId === $hostId) jsonErr('Invalid target.');

            Database::query('DELETE FROM players WHERE id = ? AND room_id = ?', [$targetId, (int)$room['id']]);
            jsonOk();
        }

        // ── Ping ─────────────────────────────────────────────────────────────
        case 'ping': {
            $playerId = requirePlayer();
            Database::query(
                'UPDATE players SET last_seen_at = CURRENT_TIMESTAMP, is_afk = 0 WHERE id = ?',
                [$playerId]
            );
            jsonOk();
        }

        // ── Recent Log ────────────────────────────────────────────────────────
        case 'log': {
            requirePlayer();
            $room = requireRoom();
            $logs = Database::fetchAll(
                'SELECT gl.action, gl.details, gl.created_at, p.display_name
                 FROM game_log gl
                 LEFT JOIN players p ON p.id = gl.player_id
                 WHERE gl.room_id = ?
                 ORDER BY gl.id DESC LIMIT 20',
                [(int)$room['id']]
            );
            jsonOk(['log' => array_reverse($logs)]);
        }

        default:
            jsonErr('Unknown action.', 404);
    }
} catch (RuntimeException $e) {
    jsonErr($e->getMessage());
} catch (Throwable $e) {
    error_log('UNO API error: ' . $e->getMessage() . ' ' . $e->getTraceAsString());
    jsonErr('Internal server error.', 500);
}
