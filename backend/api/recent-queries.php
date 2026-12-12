<?php

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_token.php';

$authUser = authenticate_user_from_token($conn, null);
if ($authUser === null) {
    http_response_code(401);
    echo json_encode([
        'status' => 'error',
        'error_code' => 'UNAUTHORIZED',
        'message' => 'Authentication required',
    ]);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$input = [];
if ($method === 'POST') {
    $decoded = json_decode(file_get_contents('php://input'), true);
    if (is_array($decoded)) {
        $input = $decoded;
    }
}

$suppliedUserId = isset($input['user_id']) ? (int)$input['user_id'] : (isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0);
if ($suppliedUserId > 0 && $suppliedUserId !== (int)$authUser['id']) {
    http_response_code(403);
    echo json_encode([
        'status' => 'error',
        'error_code' => 'FORBIDDEN',
        'message' => 'Forbidden: user_id does not match authenticated user',
    ]);
    exit;
}

$userId = (int)$authUser['id'];
$limit = (int)($input['limit'] ?? $_GET['limit'] ?? 3);
if ($limit <= 0) {
    $limit = 3;
} elseif ($limit > 10) {
    $limit = 10;
}

// Optional write mode: log locally-answered queries so App & Web share the exact same recent list
if ($method === 'POST' && isset($input['question'])) {
    $question = trim((string)$input['question']);
    if ($question !== '') {
        if (mb_strlen($question) > 500) {
            $question = mb_substr($question, 0, 500);
        }
        $answer = trim((string)($input['answer'] ?? ''));
        $ins = $conn->prepare("INSERT INTO query_logs (user_id, question, answer) VALUES (?, ?, ?)");
        if ($ins) {
            $ins->bind_param('iss', $userId, $question, $answer);
            $ins->execute();
            $ins->close();
        }
    }
}

$stmt = $conn->prepare(
    "SELECT q.question,
            COALESCE(
                NULLIF(TRIM(q.answer), ''),
                (
                    SELECT q2.answer
                    FROM query_logs q2
                    WHERE q2.user_id = q.user_id
                      AND q2.question = q.question
                      AND TRIM(q2.answer) <> ''
                    ORDER BY q2.id DESC
                    LIMIT 1
                ),
                ''
            ) AS answer
     FROM query_logs q
     INNER JOIN (
         SELECT MAX(id) AS max_id
         FROM query_logs
         WHERE user_id = ? AND TRIM(question) <> ''
         GROUP BY question
     ) latest ON q.id = latest.max_id
     ORDER BY q.id DESC
     LIMIT ?"
);

if (!$stmt) {
    tc_log_server_error('recent-queries', 'Prepare failed: ' . $conn->error);
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'error_code' => 'RECENT_QUERIES_ERROR',
        'message' => 'Failed to load recent queries',
    ]);
    exit;
}

$stmt->bind_param('ii', $userId, $limit);
$stmt->execute();
$result = $stmt->get_result();

$queries = [];
$items = [];
while ($row = $result->fetch_assoc()) {
    $q = trim((string)($row['question'] ?? ''));
    if ($q !== '') {
        $queries[] = $q;
        $items[] = [
            'question' => $q,
            'answer' => trim((string)($row['answer'] ?? '')),
        ];
    }
}
$stmt->close();

echo json_encode([
    'status' => 'ok',
    'queries' => $queries,
    'items' => $items,
]);
