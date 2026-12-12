<?php

class Database {

    private static $instance = null;
    private $pdo;

    private function __construct() {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        $this->pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        self::requireStrictSqlMode($this->pdo);
    }

    /** Preserve server-configured SQL modes and fail closed if strict mode cannot be enabled.
     * This affects only this PDO session, not XAMPP or other database connections.
     */
    public static function requireStrictSqlMode(PDO $pdo): void {
        $mode = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        if (!is_string($mode)) {
            throw new RuntimeException('Unable to verify the database SQL mode.');
        }
        $strict = '/(?:^|,)(STRICT_TRANS_TABLES|STRICT_ALL_TABLES)(?:,|$)/';
        if (!preg_match($strict, $mode)) {
            $pdo->exec("SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'STRICT_TRANS_TABLES')");
            $mode = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
            if (!is_string($mode) || !preg_match($strict, $mode)) {
                throw new RuntimeException('Strict database SQL mode could not be enabled.');
            }
        }
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new Database();
        }
        return self::$instance;
    }

    public function getConnection() {
        return $this->pdo;
    }
}