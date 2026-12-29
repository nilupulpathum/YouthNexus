<?php
/** Fail closed before any integration fixture is written. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require __DIR__ . '/../app/core/config.php';
$db = $argv[1] ?? '';
try {
    if (count($argv) !== 2 || !preg_match('/^youthnexus_qi_test_[0-9_]+$/D', $db)
        || strcasecmp($db, DB_NAME) === 0 || !in_array(DB_HOST, ['127.0.0.1', 'localhost'], true)) {
        throw new RuntimeException('Not a separate local disposable database.');
    }
    $pdo = new PDO('mysql:host='.DB_HOST.';dbname='.$db.';charset='.DB_CHARSET, DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $db) {
        throw new RuntimeException('Unexpected database target.');
    }
    $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('user', array_map('strtolower', $tables), true) || count($tables) < 60) {
        throw new RuntimeException('Incomplete schema clone.');
    }
    foreach ($tables as $table) {
        $identifier = str_replace('`', '``', $table);
        if ($pdo->query("SELECT 1 FROM `$identifier` LIMIT 1")->fetchColumn() !== false) {
            throw new RuntimeException("Database $db is not empty ($table); create fresh clones.");
        }
    }
    echo "PASS $db is a separate empty schema (".count($tables)." tables).\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL integration preflight: '.$e->getMessage().PHP_EOL);
    exit(1);
}
