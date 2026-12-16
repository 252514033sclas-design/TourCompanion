<?php
/**
 * Isolated security hardening tests (runs ONLY against tourcompanion_test).
 * Covers:
 *  - Broken access control (401 no token, 403 forged user_id, 200 own data)
 *  - register.php returns signed bearer token
 *  - display_errors off + generic error response (no SQL/exception leaks)
 *  - login.php / register.php brute-force rate limiting (429 after 10 failures)
 */
declare(strict_types=1);

putenv('DB_NAME=tourcompanion_test');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_token.php';
require_once __DIR__ . '/../rate_limit.php';

$pass = 0;
$fail = 0;

function sec_assert(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        echo "PASS: {$label}\n";
        $pass++;
    } else {
        echo "FAIL: {$label}\n";
        $fail++;
    }
}

// Seed two isolated users inside tourcompanion_test (cleaned up at end)
$emailA = 'sec_test_a_' . getmypid() . '@example.test';
$emailB = 'sec_test_b_' . getmypid() . '@example.test';
$emailReg = 'sec_test_reg_' . getmypid() . '@example.test';
$pwHash = password_hash('ValidPass123!', PASSWORD_DEFAULT);

$st = $conn->prepare("INSERT INTO users (name, email, password_hash, is_admin) VALUES (?, ?, ?, 0)");
$nameA = 'SecUserA';
$st->bind_param('sss', $nameA, $emailA, $pwHash);
$st->execute();
$userAId = (int)$st->insert_id;

$nameB = 'SecUserB';
$st->bind_param('sss', $nameB, $emailB, $pwHash);
$st->execute();
$userBId = (int)$st->insert_id;
$st->close();

$tokenA = issue_auth_token(['id' => $userAId, 'name' => $nameA, 'is_admin' => 0]);

// Start an isolated PHP built-in server pointing strictly at tourcompanion_test
$port = 18091;
$docRoot = realpath(__DIR__ . '/..');
$phpBin = PHP_BINARY;
$cmd = sprintf(
    'DB_NAME=tourcompanion_test %s -S 127.0.0.1:%d -t %s',
    escapeshellarg($phpBin),
    $port,
    escapeshellarg((string)$docRoot)
);

$nullSink = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$descriptors = [0 => ['pipe', 'r'], 1 => ['file', $nullSink, 'w'], 2 => ['file', $nullSink, 'w']];
$env = array_merge($_ENV, getenv(), ['DB_NAME' => 'tourcompanion_test']);
$proc = proc_open(
    [$phpBin, '-S', "127.0.0.1:{$port}", '-t', (string)$docRoot],
    $descriptors,
    $pipes,
    (string)$docRoot,
    $env
);
if (!is_resource($proc)) {
    fwrite(STDERR, "Failed to start local PHP test server\n");
    exit(1);
}

// Wait for server socket
$ready = false;
for ($i = 0; $i < 30; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(100000);
}
if (!$ready) {
    proc_terminate($proc);
    fwrite(STDERR, "Local PHP test server did not become ready\n");
    exit(1);
}

function http_json(string $url, string $method = 'POST', ?array $body = null, ?string $token = null): array {
    $ch = curl_init($url);
    $headers = ['Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 10,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = json_decode($raw, true);
    return ['code' => $code, 'raw' => $raw, 'json' => is_array($json) ? $json : []];
}

try {
    tc_ensure_rate_limit_table($conn);
    $conn->query("DELETE FROM auth_rate_limits WHERE bucket_key LIKE 'register:%' OR bucket_key LIKE 'login:%'");
    $base = "http://127.0.0.1:{$port}/api";

    // 1. display_errors is disabled
    sec_assert(ini_get('display_errors') === '0' || ini_get('display_errors') === '', 'display_errors is off in config.php');

    // 2. Missing bearer token -> 401 on all 4 per-user endpoints
    foreach ([
        ['profile.php', ['user_id' => $userAId]],
        ['safety-checkin.php', ['user_id' => $userAId, 'status' => 'safe']],
        ['safety-status.php', ['user_id' => $userAId]],
        ['recent-queries.php', ['user_id' => $userAId, 'limit' => 3]],
    ] as [$ep, $payload]) {
        $res = http_json("{$base}/{$ep}", 'POST', $payload, null);
        sec_assert($res['code'] === 401, "{$ep} without token returns 401 (got {$res['code']})");
    }

    // 3. User A token with User B forged user_id -> 403 on all 4 per-user endpoints
    foreach ([
        ['profile.php', ['user_id' => $userBId]],
        ['safety-checkin.php', ['user_id' => $userBId, 'status' => 'safe']],
        ['safety-status.php', ['user_id' => $userBId]],
        ['recent-queries.php', ['user_id' => $userBId, 'question' => 'spoof', 'answer' => 'x']],
    ] as [$ep, $payload]) {
        $res = http_json("{$base}/{$ep}", 'POST', $payload, $tokenA);
        sec_assert($res['code'] === 403, "{$ep} with forged user_id (A->B) returns 403 (got {$res['code']})");
    }

    // 4. User A normal flows succeed with token (no user_id required)
    $pRes = http_json("{$base}/profile.php", 'POST', [], $tokenA);
    sec_assert($pRes['code'] === 200 && (int)($pRes['json']['user']['id'] ?? 0) === $userAId, 'profile.php returns User A profile with token');

    $cRes = http_json("{$base}/safety-checkin.php", 'POST', ['status' => 'safe'], $tokenA);
    sec_assert($cRes['code'] === 200 && ($cRes['json']['status'] ?? '') === 'ok', 'safety-checkin.php saves check-in for User A with token');

    $sRes = http_json("{$base}/safety-status.php", 'POST', [], $tokenA);
    sec_assert($sRes['code'] === 200 && ($sRes['json']['checkin']['status'] ?? '') === 'safe', 'safety-status.php returns User A latest status');

    $rqW = http_json("{$base}/recent-queries.php", 'POST', ['question' => 'SecTest query?', 'answer' => 'SecTest answer'], $tokenA);
    sec_assert($rqW['code'] === 200 && in_array('SecTest query?', $rqW['json']['queries'] ?? [], true), 'recent-queries.php logs and returns only User A queries');

    // 5. register.php returns a signed bearer token
    $regRes = http_json("{$base}/register.php", 'POST', [
        'name' => 'SecRegUser',
        'email' => $emailReg,
        'password' => 'ValidPass123!',
    ]);
    sec_assert(
        $regRes['code'] === 200 && !empty($regRes['json']['token']) && (int)($regRes['json']['user_id'] ?? 0) > 0,
        'register.php returns bearer token on signup'
    );

    // 6. Rate limiting on login.php: 10 failed attempts -> 11th returns 429
    tc_ensure_rate_limit_table($conn);
    $conn->query("DELETE FROM auth_rate_limits WHERE bucket_key LIKE 'login:%'");
    $lastCodes = [];
    for ($i = 1; $i <= 11; $i++) {
        $lr = http_json("{$base}/login.php", 'POST', [
            'email' => $emailA,
            'password' => 'WrongPassword!',
        ]);
        $lastCodes[] = $lr['code'];
    }
    sec_assert($lastCodes[9] === 401 && $lastCodes[10] === 429, 'login.php throttles 11th attempt with HTTP 429 (codes: ' . implode(',', $lastCodes) . ')');

    // Verify generic message on 429
    $throttled = http_json("{$base}/login.php", 'POST', ['email' => $emailA, 'password' => 'ValidPass123!']);
    sec_assert(
        $throttled['code'] === 429 && stripos((string)($throttled['json']['message'] ?? ''), 'Too many attempts') !== false,
        'login.php returns generic rate-limit message on 429'
    );

    // Clear rate limit & verify valid login works again
    $conn->query("DELETE FROM auth_rate_limits WHERE bucket_key LIKE 'login:%'");
    $okLogin = http_json("{$base}/login.php", 'POST', ['email' => $emailA, 'password' => 'ValidPass123!']);
    sec_assert($okLogin['code'] === 200 && !empty($okLogin['json']['token']), 'login.php succeeds after rate-limit window cleared');

} finally {
    proc_terminate($proc);
    @proc_close($proc);
    $conn->query("DELETE FROM safety_checkins WHERE user_id IN ({$userAId}, {$userBId})");
    $conn->query("DELETE FROM query_logs WHERE user_id IN ({$userAId}, {$userBId})");
    $conn->query("DELETE FROM auth_rate_limits WHERE bucket_key LIKE 'login:%' OR bucket_key LIKE 'register:%'");
    $conn->query("DELETE FROM users WHERE email IN ('{$emailA}', '{$emailB}', '{$emailReg}')");
}

echo "\nSummary: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
