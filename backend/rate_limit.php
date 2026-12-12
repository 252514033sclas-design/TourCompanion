<?php
declare(strict_types=1);

/**
 * Simple per-IP and per-account rate limiting for login/register endpoints.
 */

if (!function_exists('tc_ensure_rate_limit_table')) {
    function tc_ensure_rate_limit_table(mysqli $conn): void {
        static $ready = false;
        if ($ready) {
            return;
        }
        $conn->query(
            "CREATE TABLE IF NOT EXISTS auth_rate_limits (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                bucket_key VARCHAR(191) NOT NULL,
                attempted_at INT UNSIGNED NOT NULL,
                INDEX idx_bucket_time (bucket_key, attempted_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $ready = true;
    }
}

if (!function_exists('tc_client_ip')) {
    function tc_client_ip(): string {
        $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
        return $ip !== '' ? $ip : '127.0.0.1';
    }
}

if (!function_exists('tc_rate_limit_buckets')) {
    function tc_rate_limit_buckets(string $scope, string $ip, string $account = ''): array {
        $buckets = ["{$scope}:ip:" . substr($ip, 0, 64)];
        $acct = strtolower(trim($account));
        if ($acct !== '') {
            $buckets[] = "{$scope}:acct:" . substr(hash('sha256', $acct), 0, 32);
        }
        return $buckets;
    }
}

if (!function_exists('tc_is_rate_limited')) {
    function tc_is_rate_limited(
        mysqli $conn,
        string $scope,
        string $ip,
        string $account = '',
        int $maxAttempts = 10,
        int $windowSeconds = 900
    ): bool {
        tc_ensure_rate_limit_table($conn);
        $cutoff = time() - $windowSeconds;
        foreach (tc_rate_limit_buckets($scope, $ip, $account) as $bucket) {
            $stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM auth_rate_limits WHERE bucket_key = ? AND attempted_at >= ?");
            if (!$stmt) {
                continue;
            }
            $stmt->bind_param('si', $bucket, $cutoff);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ((int)($row['cnt'] ?? 0) >= $maxAttempts) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('tc_record_failed_attempt')) {
    function tc_record_failed_attempt(mysqli $conn, string $scope, string $ip, string $account = ''): void {
        tc_ensure_rate_limit_table($conn);
        $now = time();
        $staleCutoff = $now - 3600;
        // Opportunistic light cleanup
        if (random_int(1, 20) === 1) {
            $conn->query("DELETE FROM auth_rate_limits WHERE attempted_at < {$staleCutoff}");
        }
        foreach (tc_rate_limit_buckets($scope, $ip, $account) as $bucket) {
            $stmt = $conn->prepare("INSERT INTO auth_rate_limits (bucket_key, attempted_at) VALUES (?, ?)");
            if ($stmt) {
                $stmt->bind_param('si', $bucket, $now);
                $stmt->execute();
                $stmt->close();
            }
        }
    }
}

if (!function_exists('tc_clear_rate_limit')) {
    function tc_clear_rate_limit(mysqli $conn, string $scope, string $ip, string $account = ''): void {
        tc_ensure_rate_limit_table($conn);
        foreach (tc_rate_limit_buckets($scope, $ip, $account) as $bucket) {
            $stmt = $conn->prepare("DELETE FROM auth_rate_limits WHERE bucket_key = ?");
            if ($stmt) {
                $stmt->bind_param('s', $bucket);
                $stmt->execute();
                $stmt->close();
            }
        }
    }
}
