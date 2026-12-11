<?php
declare(strict_types=1);

/**
 * Signed HMAC-SHA256 bearer token helper for server-side reviewer authentication.
 */

function get_auth_token_secret(): string {
    $env = getenv('AUTH_TOKEN_SECRET');
    if (is_string($env) && strlen($env) >= 16) {
        return $env;
    }
    $secretsPath = __DIR__ . '/config_secrets.php';
    if (is_file($secretsPath)) {
        $secrets = require $secretsPath;
        if (is_array($secrets) && !empty($secrets['AUTH_TOKEN_SECRET']) && $secrets['AUTH_TOKEN_SECRET'] !== 'REPLACE_WITH_64_CHAR_RANDOM_HEX_SECRET') {
            return (string)$secrets['AUTH_TOKEN_SECRET'];
        }
    }
    throw new RuntimeException('AUTH_TOKEN_SECRET is not configured in environment or backend/config_secrets.php');
}

function base64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64url_decode(string $data): string {
    $pad = strlen($data) % 4;
    if ($pad > 0) {
        $data .= str_repeat('=', 4 - $pad);
    }
    $decoded = base64_decode(strtr($data, '-_', '+/'), true);
    return $decoded === false ? '' : $decoded;
}

function issue_auth_token(array $user, int $ttlSeconds = 86400): string {
    $now = time();
    $payload = [
        'sub' => (int)($user['id'] ?? 0),
        'name' => (string)($user['name'] ?? ''),
        'is_admin' => (int)($user['is_admin'] ?? 0),
        'iat' => $now,
        'exp' => $now + $ttlSeconds,
    ];
    $payloadB64 = base64url_encode((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
    $sig = hash_hmac('sha256', $payloadB64, get_auth_token_secret(), true);
    return $payloadB64 . '.' . base64url_encode($sig);
}

function verify_auth_token(?string $token): ?array {
    if ($token === null || trim($token) === '') {
        return null;
    }
    $raw = trim($token);
    if (stripos($raw, 'Bearer ') === 0) {
        $raw = trim(substr($raw, 7));
    }
    $parts = explode('.', $raw);
    if (count($parts) !== 2) {
        return null;
    }
    [$payloadB64, $sigB64] = $parts;
    $expectedSig = base64url_encode(hash_hmac('sha256', $payloadB64, get_auth_token_secret(), true));
    if (!hash_equals($expectedSig, $sigB64)) {
        return null;
    }
    $payload = json_decode(base64url_decode($payloadB64), true);
    if (!is_array($payload) || empty($payload['sub']) || empty($payload['exp']) || time() > (int)$payload['exp']) {
        return null;
    }
    return $payload;
}

function get_authorization_header_value(): ?string {
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        return (string)$_SERVER['HTTP_AUTHORIZATION'];
    }
    if (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        return (string)$_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    if (function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        foreach ($headers as $k => $v) {
            if (strcasecmp((string)$k, 'Authorization') === 0) {
                return (string)$v;
            }
        }
    }
    return null;
}

/**
 * Derive authenticated user purely from bearer token + live `users` table (never POST body).
 */
function authenticate_user_from_token(mysqli $conn, ?string $tokenOverride = null): ?array {
    $token = $tokenOverride ?? get_authorization_header_value();
    $claims = verify_auth_token($token);
    if ($claims === null) {
        return null;
    }
    $uid = (int)$claims['sub'];
    if ($uid <= 0) {
        return null;
    }
    $stmt = $conn->prepare("SELECT id, name, is_admin FROM users WHERE id = ? LIMIT 1");
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return null;
    }
    return [
        'id' => (int)$row['id'],
        'name' => (string)$row['name'],
        'is_admin' => (int)$row['is_admin'],
    ];
}
