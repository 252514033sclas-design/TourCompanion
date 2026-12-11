<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

function ds_clean(?string $s, int $max = 500): string {
    if ($s === null) return '';
    $c = trim((string)preg_replace('/\s+/', ' ', strip_tags($s)));
    return mb_substr($c, 0, $max, 'UTF-8');
}

function get_data_sources_payload(mysqli $conn): array {
    $counts = [
        'imd_chennai' => 0,
        'wikidata_destinations' => 0,
        'wikivoyage_chennai' => 0,
        'mtc_chennai' => 0,
        'tn_tourism_chennai' => 0,
    ];

    $tableCountMap = [
        'imd_weather_live' => 'imd_chennai',
        'imd_warnings_live' => 'imd_chennai',
        'destination_source_checks' => 'wikidata_destinations',
        'destination_notes' => 'wikivoyage_chennai',
        'transport_verification' => 'mtc_chennai',
    ];
    foreach ($tableCountMap as $tbl => $sid) {
        $r = @$conn->query("SELECT COUNT(*) AS c FROM `{$tbl}`");
        if ($r && ($row = $r->fetch_assoc())) {
            $counts[$sid] += (int)$row['c'];
        }
    }

    $lastRuns = [];
    $rRes = @$conn->query(
        "SELECT sr.source_name, sr.status, sr.weather_rows, sr.error_message, sr.finished_at
         FROM scrape_runs sr
         INNER JOIN (
             SELECT source_name, MAX(id) AS max_id FROM scrape_runs GROUP BY source_name
         ) latest ON sr.id = latest.max_id"
    );
    if ($rRes) {
        while ($row = $rRes->fetch_assoc()) {
            $lastRuns[$row['source_name']] = $row;
        }
    }

    $sources = [];
    $limit = 20;
    $stmt = $conn->prepare(
        "SELECT source_id, name, owner, url, licence_name, licence_status, licence_url, attribution_text,
                robots_result, terms_checked_on, terms_notes, is_allowed, updated_at
         FROM sources
         ORDER BY is_allowed DESC, name ASC
         LIMIT ?"
    );
    if ($stmt) {
        $stmt->bind_param('i', $limit);
        if ($stmt->execute()) {
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $sid = $row['source_id'];
                $sName = $row['name'];
                $run = $lastRuns[$sName] ?? null;
                $sources[] = [
                    'source_id' => ds_clean($sid, 64),
                    'name' => ds_clean($sName, 120),
                    'owner' => ds_clean($row['owner'], 120),
                    'url' => ds_clean($row['url'], 255),
                    'licence_name' => ds_clean($row['licence_name'], 80),
                    'licence_status' => ds_clean($row['licence_status'] ?? 'verified', 80),
                    'licence_url' => ds_clean($row['licence_url'], 255),
                    'attribution_text' => ds_clean($row['attribution_text'], 255),
                    'robots_result' => ds_clean($row['robots_result'], 255),
                    'terms_checked_on' => $row['terms_checked_on'],
                    'terms_notes' => ds_clean($row['terms_notes'], 500),
                    'is_allowed' => (int)$row['is_allowed'],
                    'updated_at' => $row['updated_at'],
                    'updated_display' => $row['updated_at'] ? date('d M Y, h:i A', strtotime($row['updated_at'])) : 'Never / Skipped',
                    'row_count' => $counts[$sid] ?? 0,
                    'last_run_status' => $run['status'] ?? ((int)$row['is_allowed'] === 0 ? 'skipped' : 'pending'),
                    'last_run_at' => $run['finished_at'] ?? null,
                    'last_error' => $run['error_message'] ?? null,
                ];
            }
        }
        $stmt->close();
    }

    return [
        'status' => 'success',
        'sources' => $sources,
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

    echo json_encode(
        get_data_sources_payload($conn),
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    );
}
