<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/Database.php';

$pdo = Database::getInstance();

$tables = ['game_log', 'hands', 'game_state', 'players', 'rooms'];

foreach ($tables as $table) {
    $pdo->exec("DELETE FROM {$table}");
}

if (DB_TYPE === 'sqlite') {
    $pdo->exec('VACUUM');
}

echo "All rooms and game data wiped.\n";
