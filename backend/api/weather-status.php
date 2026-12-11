<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

function safe_plain_text(?string $val, int $maxLen = 500): string {
    if ($val === null) {
        return '';
    }
    $clean = trim((string)preg_replace('/\s+/', ' ', strip_tags($val)));
    return mb_substr($clean, 0, $maxLen, 'UTF-8');
}

function get_imd_weather_payload(mysqli $conn): array {
    $stations = [];
    $warnings = [];
    $updatedAt = null;
    $sourceName = 'IMD Chennai';
    $sourceUrl = 'https://mausam.imd.gov.in/imd_latest/contents/Todaysweather_mc.php?id=26';

    $wSql = "SELECT station_name, obs_date, temp_max_c, temp_min_c, humidity_0830, humidity_1730,
                    rainfall_mm, rainfall_text, forecast_text, issued_at, source_name, source_url, scraped_at
             FROM imd_weather_live
             ORDER BY (station_name = 'CHENNAI-NUNGAMBAKKAM') DESC,
                      (station_name = 'CHENNAI-MEENAMBAKKAM') DESC,
                      station_name ASC
             LIMIT ?";
    $limit = 10;
    $stmt = $conn->prepare($wSql);
    if ($stmt) {
        $stmt->bind_param('i', $limit);
        if ($stmt->execute()) {
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $row['station_name'] = safe_plain_text($row['station_name'], 80);
                $row['rainfall_text'] = safe_plain_text($row['rainfall_text'], 40);
                $row['forecast_text'] = safe_plain_text($row['forecast_text'], 500);
                $row['source_name'] = safe_plain_text($row['source_name'], 80);
                $row['source_url'] = safe_plain_text($row['source_url'], 255);
                if ($updatedAt === null && !empty($row['scraped_at'])) {
                    $updatedAt = $row['scraped_at'];
                }
                $stations[] = $row;
            }
        }
        $stmt->close();
    }

    $warnSql = "SELECT district, warning_type, severity, valid_from, valid_to, warning_text,
                       source_name, source_url, scraped_at
                FROM imd_warnings_live
                ORDER BY (district = 'CHENNAI') DESC, district ASC
                LIMIT ?";
    $wLimit = 10;
    $wStmt = $conn->prepare($warnSql);
    if ($wStmt) {
        $wStmt->bind_param('i', $wLimit);
        if ($wStmt->execute()) {
            $res = $wStmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $row['district'] = safe_plain_text($row['district'], 80);
                $row['warning_type'] = safe_plain_text($row['warning_type'], 120);
                $row['severity'] = safe_plain_text($row['severity'], 40);
                $row['warning_text'] = safe_plain_text($row['warning_text'], 500);
                $row['source_name'] = safe_plain_text($row['source_name'], 80);
                $row['source_url'] = safe_plain_text($row['source_url'], 255);
                if ($updatedAt === null && !empty($row['scraped_at'])) {
                    $updatedAt = $row['scraped_at'];
                }
                $warnings[] = $row;
            }
        }
        $wStmt->close();
    }

    $primary = $stations[0] ?? null;
    $chennaiWarning = null;
    foreach ($warnings as $w) {
        if (strtoupper($w['district']) === 'CHENNAI') {
            $chennaiWarning = $w;
            break;
        }
    }

    // Simple rule-based umbrella/raincoat advisory from stored IMD data only
    $umbrellaNeeded = false;
    $rainReasons = [];
    foreach ($stations as $st) {
        $mm = $st['rainfall_mm'] !== null ? (float)$st['rainfall_mm'] : 0.0;
        $rText = strtoupper((string)($st['rainfall_text'] ?? ''));
        if ($mm > 0.0 || ($rText !== '' && $rText !== 'NIL' && $rText !== 'NA' && $rText !== '--')) {
            $umbrellaNeeded = true;
            $rainReasons[] = $st['station_name'] . ' rainfall ' . $st['rainfall_text'];
        }
    }
    foreach ($warnings as $w) {
        $sev = strtolower((string)$w['severity']);
        $txt = strtolower((string)$w['warning_text']);
        if ($sev !== 'green' || strpos($txt, 'rain') !== false || strpos($txt, 'thunderstorm') !== false || strpos($txt, 'drizzle') !== false) {
            if (strpos($txt, 'no warning') === false) {
                $umbrellaNeeded = true;
                $rainReasons[] = $w['district'] . ': ' . $w['warning_text'];
            }
        }
    }

    $packingSuggestion = $umbrellaNeeded
        ? 'Pack an umbrella or raincoat (' . implode('; ', array_slice($rainReasons, 0, 2)) . ').'
        : 'No rain recorded or active rain warning right now; light cotton wear & water bottle recommended.';

    $updatedDisplay = $updatedAt ? date('d M Y, h:i A', strtotime($updatedAt)) : null;
    $observedAt = $primary['issued_at'] ?? null;
    $observedDisplay = $observedAt ? date('d M Y, h:i A', strtotime((string)$observedAt)) : null;
    $isStale = false;
    $staleWarning = null;
    if ($updatedAt !== null) {
        $ageSec = time() - strtotime($updatedAt);
        if ($ageSec > 86400) {
            $isStale = true;
            $staleWarning = 'Weather data is older than 24 hours; run the IMD Chennai sync for fresh observations.';
        }
    }

    return [
        'status' => 'success',
        'data' => $stations,
        'primary' => $primary,
        'warnings' => $warnings,
        'chennai_warning' => $chennaiWarning,
        'observed_at' => $observedAt,
        'observed_display' => $observedDisplay,
        'fetched_at' => $updatedAt,
        'updated_at' => $updatedAt,
        'updated_display' => $updatedDisplay,
        'is_stale' => $isStale,
        'stale_warning' => $staleWarning,
        'source_name' => $sourceName,
        'source_url' => $sourceUrl,
        'umbrella_advisory' => $umbrellaNeeded,
        'packing_suggestion' => $packingSuggestion,
    ];
}

if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');

    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Only GET requests are allowed']);
        exit;
    }

    try {
        $payload = get_imd_weather_payload($conn);
        echo json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'message' => 'Failed to load weather status',
            'source_name' => 'IMD Chennai',
            'data' => [],
            'warnings' => []
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
    }
}
