<?php
/**
 * database.php — PDO Singleton Connection
 * DB: mdms_db | Host: localhost | User: root | Pass: (empty)
 */

declare(strict_types=1);

function get_pdo(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        // Fix SEC-16: credentials come from the environment; local XAMPP defaults kept as fallback.
        $host = getenv('MDMS_DB_HOST') ?: 'localhost';
        $name = getenv('MDMS_DB_NAME') ?: 'mdms_db';
        $user = getenv('MDMS_DB_USER') ?: 'root';
        $pass = getenv('MDMS_DB_PASS');
        $pass = ($pass === false) ? '' : $pass;
        $dsn = 'mysql:host=' . $host . ';dbname=' . $name . ';charset=utf8mb4';
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            // Fix FIN-03: STRICT mode so invalid enum values fail loudly instead of saving ''
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'",
        ];

        try {
            $pdo = new PDO($dsn, $user, $pass, $options);
        } catch (PDOException $e) {
            // In production, never expose the message; log it instead.
            error_log('DB Connection failed: ' . $e->getMessage());
            http_response_code(503);
            die('Database connection error. Please contact the administrator.');
        }
    }

    return $pdo;
}
