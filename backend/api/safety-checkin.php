<?php

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_token.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        "status" => "error",
        "message" => "Only POST requests are allowed"
    ]);
    exit;
}

$authUser = authenticate_user_from_token($conn, null);
if ($authUser === null) {
    http_response_code(401);
    echo json_encode([
        "status" => "error",
        "error_code" => "UNAUTHORIZED",
        "message" => "Authentication required"
    ]);
    exit;
}

$input = json_decode(file_get_contents("php://input"), true);
if (!is_array($input)) {
    $input = [];
}

if (isset($input['user_id']) && (int)$input['user_id'] > 0 && (int)$input['user_id'] !== (int)$authUser['id']) {
    http_response_code(403);
    echo json_encode([
        "status" => "error",
        "error_code" => "FORBIDDEN",
        "message" => "Forbidden: user_id does not match authenticated user"
    ]);
    exit;
}

$userId = (int)$authUser['id'];
$status = trim((string)($input['status'] ?? 'safe'));

$allowedStatuses = ["safe", "need_help"];
if (!in_array($status, $allowedStatuses, true)) {
    http_response_code(400);
    echo json_encode([
        "status" => "error",
        "message" => "Invalid safety status"
    ]);
    exit;
}

$stmt = $conn->prepare(
    "INSERT INTO safety_checkins (user_id, status)
     VALUES (?, ?)"
);
if (!$stmt) {
    tc_log_server_error('safety-checkin', 'Prepare failed: ' . $conn->error);
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "error_code" => "CHECKIN_PREPARE_ERROR",
        "message" => "Unable to save safety check-in"
    ]);
    exit;
}

$stmt->bind_param("is", $userId, $status);

if ($stmt->execute()) {
    echo json_encode([
        "status" => "ok",
        "message" => "Safety check-in saved successfully",
        "checkin_id" => $stmt->insert_id
    ]);
} else {
    tc_log_server_error('safety-checkin', 'Execute failed: ' . $stmt->error);
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "error_code" => "CHECKIN_SAVE_ERROR",
        "message" => "Unable to save safety check-in"
    ]);
}

$stmt->close();
