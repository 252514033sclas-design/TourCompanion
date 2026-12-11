<?php
declare(strict_types=1);

/**
 * CLI-only script to grant or revoke reviewer/admin status (`users.is_admin`).
 * Requires explicit --id=<user_id> and interactive confirmation (no default user).
 *
 * Usage:
 *   php backend/scripts/set_admin.php --id=11
 *   php backend/scripts/set_admin.php --id=5 --revoke
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config.php';

$opts = getopt('', ['id:', 'revoke']);
$id = isset($opts['id']) ? (int)$opts['id'] : 0;
if ($id <= 0) {
    fwrite(STDERR, "Explicit --id=<user_id> is required (no default user).\n");
    exit(1);
}

$chk = $conn->prepare("SELECT id, name, email, is_admin FROM users WHERE id = ? LIMIT 1");
$chk->bind_param('i', $id);
$chk->execute();
$row = $chk->get_result()->fetch_assoc();
$chk->close();

if (!$row) {
    fwrite(STDERR, "User not found for id={$id}\n");
    exit(1);
}

$flag = isset($opts['revoke']) ? 0 : 1;
$actionLabel = $flag === 1 ? 'GRANT admin (is_admin=1)' : 'REVOKE admin (is_admin=0)';
echo "About to {$actionLabel} for user #{$row['id']} ({$row['name']}).\n";
echo "Type YES to confirm: ";
$answer = trim((string)fgets(STDIN));
if ($answer !== 'YES') {
    echo "Aborted.\n";
    exit(1);
}

$stmt = $conn->prepare("UPDATE users SET is_admin = ? WHERE id = ? LIMIT 1");
$stmt->bind_param('ii', $flag, $id);
$stmt->execute();
$stmt->close();

echo "Updated user #{$row['id']} ({$row['name']}): is_admin={$flag}\n";
