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

$stmt = $conn->prepare(
    "SELECT id, status, checked_at
     FROM safety_checkins
     WHERE user_id = ?
     ORDER BY checked_at DESC
     LIMIT 1"
);
if (!$stmt) {
    tc_log_server_error('safety-status', 'Prepare failed: ' . $conn->error);
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "error_code" => "SAFETY_STATUS_ERROR",
        "message" => "Unable to load safety status"
    ]);
    exit;
}

$stmt->bind_param("i", $userId);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    $stmt->close();
    echo json_encode([
        "status" => "ok",
        "message" => "No safety check-in found",
        "checkin" => null
    ]);
    exit;
}

$checkin = $result->fetch_assoc();
$stmt->close();

echo json_encode([
    "status" => "ok",
    "checkin" => [
        "id" => (int)$checkin['id'],
        "status" => $checkin['status'],
        "checked_at" => $checkin['checked_at']
    ]
]);
