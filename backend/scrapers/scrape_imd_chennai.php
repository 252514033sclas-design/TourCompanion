<?php
/**
 * CLI Scraper for IMD RMC Chennai Weather & District Warnings.
 * Flow: Fetch politely (>=3s gap, retries+backoff) -> Save raw snapshot ->
 *       Parse with DOMDocument/XPath -> Stage into MySQL staging tables ->
 *       Validate -> Publish atomically to live tables (or keep last good data on failure).
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("This scraper can only be run from CLI.\n");
}

date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/imd_parser.php';

define('IMD_WEATHER_URL', 'https://mausam.imd.gov.in/imd_latest/contents/Todaysweather_mc.php?id=26');
define('IMD_WARNING_URL', 'https://mausam.imd.gov.in/imd_latest/contents/districtwise-warning_mc.php?id=26');
define('IMD_USER_AGENT', 'TourCompanion-Chennai/1.0 (+local-student-project; polite-cache)');

function scraper_log(string $msg): void {
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n";
    echo $line;
    $logDir = __DIR__ . '/logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }
    @file_put_contents($logDir . '/scrape_imd_chennai.log', $line, FILE_APPEND);
}

function fetch_with_backoff(string $url, int $maxAttempts = 3, int $timeoutSec = 15): ?string {
    $delaySec = 2;
    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $timeoutSec,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => IMD_USER_AGENT,
        ]);
        $body = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if (is_string($body) && $httpCode === 200 && strlen($body) > 500) {
            scraper_log("Fetched {$url} (HTTP {$httpCode}, " . strlen($body) . " bytes, attempt {$attempt})");
            return $body;
        }
        scraper_log("Fetch attempt {$attempt}/{$maxAttempts} failed for {$url}: HTTP {$httpCode} {$err}");
        if ($attempt < $maxAttempts) {
            sleep($delaySec);
            $delaySec *= 2;
        }
    }
    return null;
}

function record_scrape_run(mysqli $conn, string $status, int $wCount, int $warnCount, ?string $error, string $startedAt): void {
    $finishedAt = date('Y-m-d H:i:s');
    $src = 'IMD Chennai';
    $errCap = $error !== null ? mb_substr($error, 0, 500, 'UTF-8') : null;
    $stmt = $conn->prepare("INSERT INTO scrape_runs (source_name, status, weather_rows, warning_rows, error_message, started_at, finished_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
    if ($stmt) {
        $stmt->bind_param('ssiisss', $src, $status, $wCount, $warnCount, $errCap, $startedAt, $finishedAt);
        $stmt->execute();
        $stmt->close();
    }
}

function stage_and_publish_imd(mysqli $conn, array $weatherRows, array $warningRows, string $refDate, string $startedAt): void {
    $conn->begin_transaction();
    try {
        $conn->query("TRUNCATE TABLE imd_weather_staging");
        $conn->query("TRUNCATE TABLE imd_warnings_staging");
        // Note: TRUNCATE commits implicitly in MySQL, so start transaction right after truncates
    } catch (Throwable $e) {
        throw $e;
    }

    $wStmt = $conn->prepare(
        "INSERT INTO imd_weather_staging
         (station_name, obs_date, temp_max_c, temp_min_c, humidity_0830, humidity_1730, rainfall_mm, rainfall_text, forecast_text, issued_at, source_name, source_url, scraped_at, content_hash)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    foreach ($weatherRows as $r) {
        $wStmt->bind_param(
            'ssddiidsssssss',
            $r['station_name'],
            $r['obs_date'],
            $r['temp_max_c'],
            $r['temp_min_c'],
            $r['humidity_0830'],
            $r['humidity_1730'],
            $r['rainfall_mm'],
            $r['rainfall_text'],
            $r['forecast_text'],
            $r['issued_at'],
            $r['source_name'],
            $r['source_url'],
            $r['scraped_at'],
            $r['content_hash']
        );
        if (!$wStmt->execute()) {
            throw new RuntimeException("Weather staging insert failed: " . $wStmt->error);
        }
    }
    $wStmt->close();

    $warnStmt = $conn->prepare(
        "INSERT INTO imd_warnings_staging
         (district, warning_type, severity, valid_from, valid_to, warning_text, source_name, source_url, scraped_at, content_hash)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    foreach ($warningRows as $r) {
        $warnStmt->bind_param(
            'ssssssssss',
            $r['district'],
            $r['warning_type'],
            $r['severity'],
            $r['valid_from'],
            $r['valid_to'],
            $r['warning_text'],
            $r['source_name'],
            $r['source_url'],
            $r['scraped_at'],
            $r['content_hash']
        );
        if (!$warnStmt->execute()) {
            throw new RuntimeException("Warnings staging insert failed: " . $warnStmt->error);
        }
    }
    $warnStmt->close();

    // Validate before publishing to live tables
    $wVal = validate_imd_weather_rows($weatherRows, $refDate);
    $warnVal = validate_imd_warning_rows($warningRows, $refDate);
    if (!$wVal['valid'] || !$warnVal['valid']) {
        $allErrors = array_merge($wVal['errors'], $warnVal['errors']);
        throw new RuntimeException("Staging validation failed (keeping last good live data): " . implode('; ', $allErrors));
    }

    $conn->begin_transaction();
    try {
        $conn->query("DELETE FROM imd_weather_live");
        $conn->query(
            "INSERT INTO imd_weather_live
             (station_name, obs_date, temp_max_c, temp_min_c, humidity_0830, humidity_1730, rainfall_mm, rainfall_text, forecast_text, issued_at, source_name, source_url, scraped_at, content_hash)
             SELECT station_name, obs_date, temp_max_c, temp_min_c, humidity_0830, humidity_1730, rainfall_mm, rainfall_text, forecast_text, issued_at, source_name, source_url, scraped_at, content_hash
             FROM imd_weather_staging"
        );

        $conn->query("DELETE FROM imd_warnings_live");
        $conn->query(
            "INSERT INTO imd_warnings_live
             (district, warning_type, severity, valid_from, valid_to, warning_text, source_name, source_url, scraped_at, content_hash)
             SELECT district, warning_type, severity, valid_from, valid_to, warning_text, source_name, source_url, scraped_at, content_hash
             FROM imd_warnings_staging"
        );
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    record_scrape_run($conn, 'success', count($weatherRows), count($warningRows), null, $startedAt);
}

$startedAt = date('Y-m-d H:i:s');
$refDate = date('Y-m-d');
scraper_log("Starting IMD RMC Chennai scrape run...");

$weatherHtml = fetch_with_backoff(IMD_WEATHER_URL);
if ($weatherHtml === null) {
    $err = "Failed to fetch IMD weather page; keeping last good data.";
    scraper_log("ERROR: {$err}");
    record_scrape_run($conn, 'error', 0, 0, $err, $startedAt);
    exit(1);
}

// Polite rate limit (>= 3s between requests)
sleep(3);

$warningHtml = fetch_with_backoff(IMD_WARNING_URL);
if ($warningHtml === null) {
    $err = "Failed to fetch IMD district warnings page; keeping last good data.";
    scraper_log("ERROR: {$err}");
    record_scrape_run($conn, 'error', 0, 0, $err, $startedAt);
    exit(1);
}

$snapDir = __DIR__ . '/snapshots';
if (!is_dir($snapDir)) {
    @mkdir($snapDir, 0775, true);
}
$stamp = date('Ymd_His');
@file_put_contents("{$snapDir}/weather_{$stamp}.html", $weatherHtml);
@file_put_contents("{$snapDir}/warning_{$stamp}.html", $warningHtml);
scraper_log("Saved raw HTML snapshots to snapshots/*_{$stamp}.html");

$scrapedAt = date('Y-m-d H:i:s');
$weatherRows = parse_imd_weather_html($weatherHtml, IMD_WEATHER_URL, $scrapedAt);
$warningRows = parse_imd_warnings_html($warningHtml, IMD_WARNING_URL, $scrapedAt);

scraper_log("Parsed weather_rows=" . count($weatherRows) . ", warning_rows=" . count($warningRows));

try {
    stage_and_publish_imd($conn, $weatherRows, $warningRows, $refDate, $startedAt);
    scraper_log("Published live IMD weather (" . count($weatherRows) . " rows) and warnings (" . count($warningRows) . " rows).");
    exit(0);
} catch (Throwable $e) {
    $err = $e->getMessage();
    scraper_log("ERROR: {$err}");
    record_scrape_run($conn, 'error', count($weatherRows), count($warningRows), $err, $startedAt);
    exit(1);
}
