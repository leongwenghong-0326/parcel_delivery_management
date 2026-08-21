<?php
/**
 * Shared DB bootstrap for API scripts that include includes/db.php
 */
$db_config = __DIR__ . '/../config/db.php';
if (!file_exists($db_config)) {
    http_response_code(500);
    die(json_encode([
        'status'  => 'error',
        'message' => 'Missing config/db.php. Copy config/db.example.php to config/db.php and set your credentials.',
    ]));
}
require_once $db_config;
