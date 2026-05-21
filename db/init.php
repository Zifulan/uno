<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/Database.php';

$pdo = Database::getInstance();

$schema = file_get_contents(__DIR__ . '/schema.sql');

// Strip single-line comments before splitting
$schema = preg_replace('/^\s*--.*$/m', '', $schema);

// Split on semicolons and execute each non-empty statement
$statements = array_filter(
    array_map('trim', explode(';', $schema)),
    fn($s) => $s !== ''
);

foreach ($statements as $sql) {
    try {
        $pdo->exec($sql);
    } catch (PDOException $e) {
        echo "Error executing: " . substr($sql, 0, 80) . "\n";
        echo "Message: " . $e->getMessage() . "\n";
        exit(1);
    }
}

echo "Database initialized successfully.\n";
