<?php

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_token.php';
require_once __DIR__ . '/../rate_limit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        "status" => "error",
        "message" => "Only POST requests are allowed"
    ]);
    exit;
}

$input = json_decode(file_get_contents("php://input"), true);
if (!is_array($input)) {
    $input = [];
}

$email = strtolower(trim((string)($input['email'] ?? '')));
$password = (string)($input['password'] ?? '');
$clientIp = tc_client_ip();

if ($email === '' || $password === '') {
    http_response_code(400);
    echo json_encode([
        "status" => "error",
        "message" => "Email and password are required"
    ]);
    exit;
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode([
        "status" => "error",
        "message" => "Invalid email address"
    ]);
    exit;
}

if (tc_is_rate_limited($conn, 'login', $clientIp, $email, 10, 900)) {
    http_response_code(429);
    echo json_encode([
        "status" => "error",
        "error_code" => "RATE_LIMITED",
        "message" => "Too many attempts. Please try again later."
    ]);
    exit;
}

$stmt = $conn->prepare(
    "SELECT id, name, email, password_hash, language, is_admin
     FROM users
     WHERE email = ?
     LIMIT 1"
);
if (!$stmt) {
    tc_log_server_error('login', 'Prepare failed: ' . $conn->error);
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "error_code" => "LOGIN_ERROR",
        "message" => "Unable to sign in right now"
    ]);
    exit;
}

$stmt->bind_param("s", $email);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    $stmt->close();
    tc_record_failed_attempt($conn, 'login', $clientIp, $email);
    http_response_code(401);
    echo json_encode([
        "status" => "error",
        "message" => "Invalid email or password"
    ]);
    exit;
}

$user = $result->fetch_assoc();
$stmt->close();

if (!password_verify($password, $user['password_hash'])) {
    tc_record_failed_attempt($conn, 'login', $clientIp, $email);
    http_response_code(401);
    echo json_encode([
        "status" => "error",
        "message" => "Invalid email or password"
    ]);
    exit;
}

tc_clear_rate_limit($conn, 'login', $clientIp, $email);
$token = issue_auth_token($user);

echo json_encode([
    "status" => "ok",
    "message" => "Login successful",
    "token" => $token,
    "user" => [
        "id" => (int)$user['id'],
        "name" => $user['name'],
        "email" => $user['email'],
        "language" => $user['language'],
        "is_admin" => (int)$user['is_admin']
    ]
]);
