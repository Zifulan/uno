<?php
define('BASE_URL', 'http://localhost/uno');
define('DB_TYPE', 'sqlite'); // 'sqlite' or 'mysql'
define('DB_PATH', __DIR__ . '/db/uno.sqlite');
define('DB_HOST', 'localhost');
define('DB_NAME', 'uno');
define('DB_USER', 'root');
define('DB_PASS', '');

// Session security settings
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
ini_set('session.use_strict_mode', '1');

define('TURN_TIMEOUT_SECONDS', 60);
define('AFK_TIMEOUT_MINUTES', 5);
define('UNO_CATCHABLE_SECONDS', 5);
define('MAX_PLAYERS', 4);
define('MIN_PLAYERS', 2);
