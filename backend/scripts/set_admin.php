<?php
declare(strict_types=1);

/**
 * CLI-only script to grant or revoke reviewer/admin status (`users.is_admin`).
 * Never exposed over HTTP.
 *
 * Usage:
 *   php backend/scripts/set_admin.php --email=user@example.com
 *   php backend/scripts/set_admin.php --email=user@example.com --revoke
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config.php';

$opts = getopt('', ['email:', 'revoke']);
$email = strtolower(trim((string)($opts['email'] ?? '')));
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Valid --email=<address> is required.\n");
    exit(1);
}

$flag = isset($opts['revoke']) ? 0 : 1;
$stmt = $conn->prepare("UPDATE users SET is_admin = ? WHERE email = ? LIMIT 1");
$stmt->bind_param('is', $flag, $email);
$stmt->execute();
$affected = $stmt->affected_rows;
$stmt->close();

$chk = $conn->prepare("SELECT id, name, email, is_admin FROM users WHERE email = ? LIMIT 1");
$chk->bind_param('s', $email);
$chk->execute();
$row = $chk->get_result()->fetch_assoc();
$chk->close();

if (!$row) {
    fwrite(STDERR, "User not found for email: {$email}\n");
    exit(1);
}

echo "Updated user #{$row['id']} ({$row['name']}, {$row['email']}): is_admin={$row['is_admin']}\n";
