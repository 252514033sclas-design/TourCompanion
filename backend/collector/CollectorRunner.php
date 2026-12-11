<?php
declare(strict_types=1);

require_once __DIR__ . '/CollectorInterface.php';

define('COLLECTOR_USER_AGENT', 'TourCompanion-Chennai/1.0 (+local-student-project; polite-cache)');

function collector_log(string $sourceId, string $msg): void {
    $line = '[' . date('Y-m-d H:i:s') . "] [{$sourceId}] {$msg}\n";
    echo $line;
    $logDir = __DIR__ . '/../scrapers/logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }
    @file_put_contents($logDir . '/collector.log', $line, FILE_APPEND);
}

function collector_save_snapshot(string $prefix, string $ext, string $content): string {
    $dir = __DIR__ . '/../scrapers/snapshots';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $path = $dir . '/' . $prefix . '_' . date('Ymd_His') . '.' . $ext;
    @file_put_contents($path, $content);
    return $path;
}

function collector_http_get(string $url, int $timeoutSec = 15, int $maxAttempts = 3, array $extraHeaders = []): ?string {
    $delaySec = 2;
    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $ch = curl_init($url);
        $headers = array_merge(['User-Agent: ' . COLLECTOR_USER_AGENT], $extraHeaders);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $timeoutSec,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headers,
        ];
        $caBundle = 'C:\\xampp\\php\\extras\\ssl\\cacert.pem';
        if (is_file($caBundle)) {
            $opts[CURLOPT_CAINFO] = $caBundle;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (is_string($body) && $httpCode >= 200 && $httpCode < 300) {
            return $body;
        }
        if ($attempt < $maxAttempts) {
            sleep($delaySec);
            $delaySec *= 2;
        }
    }
    return null;
}

/**
 * Evaluate robots.txt content for User-agent: * against a target path.
 */
function collector_check_robots_txt(string $robotsContent, string $targetPath = '/'): bool {
    $lines = preg_split('/\r?\n/', $robotsContent);
    $inStar = false;
    $disallows = [];
    foreach ($lines as $line) {
        $line = trim((string)preg_replace('/#.*$/', '', $line));
        if ($line === '') {
            continue;
        }
        if (stripos($line, 'User-agent:') === 0) {
            $ua = trim(substr($line, strlen('User-agent:')));
            $inStar = ($ua === '*');
        } elseif ($inStar && stripos($line, 'Disallow:') === 0) {
            $path = trim(substr($line, strlen('Disallow:')));
            if ($path !== '') {
                $disallows[] = $path;
            }
        }
    }
    foreach ($disallows as $d) {
        if ($d === '/' || strpos($targetPath, $d) === 0) {
            return false;
        }
    }
    return true;
}

function collector_upsert_source(mysqli $conn, array $meta, ?string $updatedAt = null): void {
    $stmt = $conn->prepare(
        "INSERT INTO sources
         (source_id, name, owner, url, licence_name, licence_status, licence_url, attribution_text, robots_result, terms_checked_on, terms_notes, is_allowed, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           name = VALUES(name),
           owner = VALUES(owner),
           url = VALUES(url),
           licence_name = VALUES(licence_name),
           licence_status = VALUES(licence_status),
           licence_url = VALUES(licence_url),
           attribution_text = VALUES(attribution_text),
           robots_result = VALUES(robots_result),
           terms_checked_on = VALUES(terms_checked_on),
           terms_notes = VALUES(terms_notes),
           is_allowed = VALUES(is_allowed),
           updated_at = COALESCE(VALUES(updated_at), updated_at)"
    );
    $isAllowed = (int)($meta['is_allowed'] ?? 1);
    $licStatus = (string)($meta['licence_status'] ?? 'verified');
    $stmt->bind_param(
        'sssssssssssis',
        $meta['source_id'],
        $meta['name'],
        $meta['owner'],
        $meta['url'],
        $meta['licence_name'],
        $licStatus,
        $meta['licence_url'],
        $meta['attribution_text'],
        $meta['robots_result'],
        $meta['terms_checked_on'],
        $meta['terms_notes'],
        $isAllowed,
        $updatedAt
    );
    $stmt->execute();
    $stmt->close();
}

function collector_record_run(mysqli $conn, string $sourceName, string $status, int $primaryRows, int $secondaryRows, ?string $error, string $startedAt): void {
    $finishedAt = date('Y-m-d H:i:s');
    $errCap = $error !== null ? mb_substr($error, 0, 500, 'UTF-8') : null;
    $stmt = $conn->prepare("INSERT INTO scrape_runs (source_name, status, weather_rows, warning_rows, error_message, started_at, finished_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
    if ($stmt) {
        $stmt->bind_param('ssiisss', $sourceName, $status, $primaryRows, $secondaryRows, $errCap, $startedAt, $finishedAt);
        $stmt->execute();
        $stmt->close();
    }
}

class CollectorRunner {
    public function run(mysqli $conn, SourceAdapterInterface $adapter, ?string $robotsTxtOverride = null, ?string $targetPath = '/', string $mode = 'publish'): array {
        $startedAt = date('Y-m-d H:i:s');
        $meta = $adapter->getSourceMeta();
        $sid = $adapter->getSourceId();
        $sName = $meta['name'];

        // Enforce robots.txt & terms policy
        if ($robotsTxtOverride !== null && !collector_check_robots_txt($robotsTxtOverride, $targetPath ?? '/')) {
            $meta['is_allowed'] = 0;
            $meta['robots_result'] = 'Disallowed by robots.txt';
        }
        collector_upsert_source($conn, $meta, null);

        if ((int)($meta['is_allowed'] ?? 0) === 0) {
            $msg = "Skipped {$sName}: disallowed by robots.txt/terms ({$meta['robots_result']})";
            collector_log($sid, $msg);
            collector_record_run($conn, $sName, 'skipped', 0, 0, $msg, $startedAt);
            return ['status' => 'skipped', 'message' => $msg, 'published' => 0, 'diff' => []];
        }

        try {
            $raw = $adapter->fetch();
            $extracted = $adapter->extract($raw);
            $normalized = $adapter->normalize($extracted);

            $recordsForWrite = $normalized;
            $statsSummary = [];
            if (method_exists($adapter, 'partitionRecords')) {
                $part = $adapter->partitionRecords($normalized);
                $recordsForWrite = $part['accepted'];
                $statsSummary = $adapter->lastStats ?? [];
                if (!empty($part['rejected'])) {
                    collector_log($sid, "Rejected " . count($part['rejected']) . " malformed records: " . json_encode($part['rejected'], JSON_UNESCAPED_UNICODE));
                }
                if (empty($recordsForWrite)) {
                    $err = 'Validation failed: 0 valid records accepted (keeping last good data).';
                    collector_log($sid, "ERROR: {$err}");
                    collector_record_run($conn, $sName, 'error', 0, 0, $err, $startedAt);
                    return ['status' => 'error', 'message' => $err, 'published' => 0, 'diff' => $statsSummary];
                }
            } else {
                $val = $adapter->validate($normalized);
                if (empty($val['valid'])) {
                    $err = 'Validation failed (keeping last good data): ' . implode('; ', $val['errors'] ?? ['unknown']);
                    collector_log($sid, "ERROR: {$err}");
                    collector_record_run($conn, $sName, 'error', 0, 0, $err, $startedAt);
                    return ['status' => 'error', 'message' => $err, 'published' => 0, 'diff' => []];
                }
            }

            if ($mode === 'dry-run') {
                collector_log($sid, "DRY-RUN (no DB staging/live writes). Stats: " . json_encode($statsSummary, JSON_UNESCAPED_UNICODE));
                foreach (array_slice($recordsForWrite, 0, 15) as $r) {
                    $line = sprintf(
                        "  [DRY-RUN] #%d %s (%s) | diff=%s | validation=%s | approval=%s",
                        $r['destination_id'] ?? 0,
                        $r['destination_name'] ?? '',
                        $r['wikidata_qid'] ?? '',
                        $r['diff_summary'] ?? '',
                        $r['validation_result'] ?? 'VALID',
                        $r['approval_status'] ?? 'pending_review'
                    );
                    echo $line . "\n";
                }
                if (count($recordsForWrite) > 15) {
                    echo "  ... (" . (count($recordsForWrite) - 15) . " more proposed records)\n";
                }
                collector_record_run($conn, $sName, 'dry-run', count($recordsForWrite), 0, null, $startedAt);
                return ['status' => 'dry-run', 'message' => 'Dry-run complete', 'published' => 0, 'diff' => $statsSummary, 'records' => $recordsForWrite];
            }

            $diff = $adapter->toStaging($conn, $recordsForWrite);
            if ($mode === 'stage') {
                collector_record_run($conn, $sName, 'staged', count($recordsForWrite), 0, null, $startedAt);
                collector_log($sid, "STAGED " . count($recordsForWrite) . " rows (live table untouched). Diff: " . json_encode($diff, JSON_UNESCAPED_UNICODE));
                return ['status' => 'staged', 'message' => 'Staged', 'published' => 0, 'diff' => $diff];
            }

            $published = $adapter->publish($conn, $recordsForWrite);
            $now = date('Y-m-d H:i:s');
            collector_upsert_source($conn, $meta, $now);
            collector_record_run($conn, $sName, 'success', $published, 0, null, $startedAt);
            collector_log($sid, "Published {$published} rows. Diff: " . json_encode($diff, JSON_UNESCAPED_UNICODE));

            return ['status' => 'success', 'message' => 'Published', 'published' => $published, 'diff' => $diff];
        } catch (Throwable $e) {
            $err = $e->getMessage();
            collector_log($sid, "ERROR: {$err}");
            collector_record_run($conn, $sName, 'error', 0, 0, $err, $startedAt);
            return ['status' => 'error', 'message' => $err, 'published' => 0, 'diff' => []];
        }
    }
}
