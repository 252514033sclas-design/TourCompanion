<?php

// Never leak PHP errors or stack traces to API clients in production.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

if (!function_exists('tc_log_server_error')) {
    function tc_log_server_error(string $context, string $message): void {
        $logDir = __DIR__ . '/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }
        $logFile = $logDir . '/api_errors.log';
        $line = sprintf("[%s] [%s] %s\n", date('Y-m-d H:i:s'), $context, str_replace(["\r", "\n"], ' ', $message));
        @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    }
}

$host = getenv('DB_HOST') ?: "localhost";
$dbname = getenv('DB_NAME') ?: "tour_companion";
$username = getenv('DB_USER') ?: "root";
$password = getenv('DB_PASS') !== false ? getenv('DB_PASS') : "";
$port = (int)(getenv('DB_PORT') ?: 3306);

$conn = new mysqli($host, $username, $password, $dbname, $port);

if ($conn->connect_error) {
    tc_log_server_error('config', 'DB connect error: ' . $conn->connect_error);
    http_response_code(500);

    die(json_encode([
        "status" => "error",
        "error_code" => "DB_CONNECTION_FAILED",
        "message" => "Database connection failed"
    ]));
}

$conn->set_charset("utf8mb4");
