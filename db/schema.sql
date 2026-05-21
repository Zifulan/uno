-- UNO Game Database Schema

CREATE TABLE IF NOT EXISTS rooms (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    code         VARCHAR(6) NOT NULL UNIQUE,
    host_player_id INTEGER,
    status       VARCHAR(16) NOT NULL DEFAULT 'waiting', -- waiting/playing/finished
    house_rules  TEXT NOT NULL DEFAULT '{}',             -- JSON
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS players (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    room_id      INTEGER NOT NULL,
    session_id   VARCHAR(128) NOT NULL,
    display_name VARCHAR(32) NOT NULL,
    seat_order   INTEGER NOT NULL DEFAULT 0,
    score        INTEGER NOT NULL DEFAULT 0,
    is_host      INTEGER NOT NULL DEFAULT 0,  -- boolean
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    is_afk       INTEGER NOT NULL DEFAULT 0,  -- boolean
    FOREIGN KEY (room_id) REFERENCES rooms(id)
);

CREATE TABLE IF NOT EXISTS game_state (
    id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    room_id             INTEGER NOT NULL UNIQUE,
    draw_pile           TEXT NOT NULL DEFAULT '[]',   -- JSON
    discard_pile        TEXT NOT NULL DEFAULT '[]',   -- JSON
    current_player_id   INTEGER,
    direction           INTEGER NOT NULL DEFAULT 1,   -- 1 or -1
    current_color       VARCHAR(8) NOT NULL DEFAULT '',
    turn_token          VARCHAR(64) NOT NULL DEFAULT '',
    phase               VARCHAR(32) NOT NULL DEFAULT 'normal',
    -- phases: normal / drew_card / challenge_pending / uno_catchable
    uno_catchable_until DATETIME,
    uno_catchable_player INTEGER,
    pending_draw_count  INTEGER NOT NULL DEFAULT 0,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (room_id) REFERENCES rooms(id)
);

CREATE TABLE IF NOT EXISTS hands (
    player_id    INTEGER NOT NULL PRIMARY KEY,
    cards        TEXT NOT NULL DEFAULT '[]', -- JSON array of card objects
    FOREIGN KEY (player_id) REFERENCES players(id)
);

CREATE TABLE IF NOT EXISTS game_log (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    room_id      INTEGER NOT NULL,
    player_id    INTEGER,
    action       VARCHAR(32) NOT NULL,
    details      TEXT NOT NULL DEFAULT '{}', -- JSON
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (room_id) REFERENCES rooms(id)
);

-- Indexes
CREATE INDEX IF NOT EXISTS idx_rooms_code       ON rooms(code);
CREATE INDEX IF NOT EXISTS idx_players_room     ON players(room_id);
CREATE INDEX IF NOT EXISTS idx_players_session  ON players(session_id);
CREATE INDEX IF NOT EXISTS idx_game_log_room    ON game_log(room_id);
