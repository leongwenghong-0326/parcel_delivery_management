<?php
/**
 * Database & app secrets — EXAMPLE FILE
 *
 * Copy this file to config/db.php and fill in your local values:
 *   copy config/db.example.php config/db.php
 *
 * config/db.php is gitignored — never commit real passwords or API keys.
 */

define('DB_HOST', 'localhost');
define('DB_NAME', 'parcel_db');
define('DB_USER', 'root');
define('DB_PASS', ''); // XAMPP default is empty; set your MySQL password here

// Optional: OpenRouteService geocoding key (https://openrouteservice.org/)
define('ORS_API_KEY', '');

function get_db_connection() {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log('Database connection failure: ' . $e->getMessage());
            throw $e;
        }
    }
    return $pdo;
}
