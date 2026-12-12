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

$name = trim((string)($input['name'] ?? ''));
$email = strtolower(trim((string)($input['email'] ?? '')));
$password = (string)($input['password'] ?? '');
$clientIp = tc_client_ip();

if (tc_is_rate_limited($conn, 'register', $clientIp, $email, 10, 900)) {
    http_response_code(429);
    echo json_encode([
        "status" => "error",
        "error_code" => "RATE_LIMITED",
        "message" => "Too many attempts. Please try again later."
    ]);
    exit;
}

if ($name === '' || $email === '' || $password === '') {
    tc_record_failed_attempt($conn, 'register', $clientIp, $email);
    http_response_code(400);
    echo json_encode([
        "status" => "error",
        "message" => "Name, email and password are required"
    ]);
    exit;
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    tc_record_failed_attempt($conn, 'register', $clientIp, $email);
    http_response_code(400);
    echo json_encode([
        "status" => "error",
        "message" => "Invalid email address"
    ]);
    exit;
}

if (strlen($password) < 6) {
    tc_record_failed_attempt($conn, 'register', $clientIp, $email);
    http_response_code(400);
    echo json_encode([
        "status" => "error",
        "message" => "Password must be at least 6 characters"
    ]);
    exit;
}

$check = $conn->prepare("SELECT id FROM users WHERE email = ?");
if (!$check) {
    tc_log_server_error('register', 'Check prepare failed: ' . $conn->error);
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "error_code" => "REGISTER_ERROR",
        "message" => "Unable to create account"
    ]);
    exit;
}

$check->bind_param("s", $email);
$check->execute();
$check->store_result();

if ($check->num_rows > 0) {
    $check->close();
    tc_record_failed_attempt($conn, 'register', $clientIp, $email);
    http_response_code(409);
    echo json_encode([
        "status" => "error",
        "message" => "Email is already registered"
    ]);
    exit;
}

$check->close();

$passwordHash = password_hash($password, PASSWORD_DEFAULT);

$stmt = $conn->prepare(
    "INSERT INTO users (name, email, password_hash)
     VALUES (?, ?, ?)"
);
if (!$stmt) {
    tc_log_server_error('register', 'Insert prepare failed: ' . $conn->error);
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "error_code" => "REGISTER_ERROR",
        "message" => "Unable to create account"
    ]);
    exit;
}

$stmt->bind_param("sss", $name, $email, $passwordHash);

if ($stmt->execute()) {
    $newUserId = (int)$stmt->insert_id;
    $userObj = [
        "id" => $newUserId,
        "name" => $name,
        "email" => $email,
        "is_admin" => 0,
    ];
    $token = issue_auth_token($userObj);

    echo json_encode([
        "status" => "ok",
        "message" => "Account created successfully",
        "user_id" => $newUserId,
        "token" => $token,
        "user" => $userObj
    ]);
} else {
    tc_log_server_error('register', 'Insert execute failed: ' . $stmt->error);
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "error_code" => "REGISTER_ERROR",
        "message" => "Unable to create account"
    ]);
}

$stmt->close();
