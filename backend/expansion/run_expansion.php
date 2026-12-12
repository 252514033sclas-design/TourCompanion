<?php
declare(strict_types=1);

/**
 * CLI orchestrator for TourCompanion Destination Expansion (Phases 1-5).
 *
 * Usage:
 *   php backend/expansion/run_expansion.php --discover [--refresh] [--csv=candidates_review.csv]
 *   php backend/expansion/run_expansion.php --promote-csv=candidates_review.csv [--actor=cli]
 *   php backend/expansion/run_expansion.php --compute-fields
 *   php backend/expansion/run_expansion.php --export-top40 [--csv=verify_top_places.csv]
 *   php backend/expansion/run_expansion.php --import-verified=verify_top_places.csv [--actor=cli]
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/CandidateDiscovery.php';

$opts = getopt('', ['discover', 'refresh', 'csv:', 'promote-csv:', 'compute-fields', 'export-top40', 'import-verified:', 'actor:']);
$actor = trim((string)($opts['actor'] ?? 'cli_admin'));
$now = date('Y-m-d H:i:s');
$today = date('Y-m-d');

function fetch_sparql_cached(string $classQid, string $category, bool $refresh): string {
    $cacheDir = dirname(__DIR__) . '/scrapers/snapshots/expansion';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0775, true);
    }
    $cacheFile = "{$cacheDir}/wikidata_{$classQid}.json";
    if (!$refresh && is_file($cacheFile) && filesize($cacheFile) > 50) {
        return (string)file_get_contents($cacheFile);
    }
    $sparql = CandidateDiscovery::buildCategorySparql($classQid, 60);
    $url = 'https://query.wikidata.org/sparql?format=json&query=' . urlencode($sparql);

    $caBundle = 'C:\\xampp\\php\\extras\\ssl\\cacert.pem';
    $ch = curl_init($url);
    $curlOpts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT      => CandidateDiscovery::USER_AGENT,
        CURLOPT_HTTPHEADER     => ['Accept: application/sparql-results+json'],
    ];
    if (is_file($caBundle)) {
        $curlOpts[CURLOPT_CAINFO] = $caBundle;
    }
    curl_setopt_array($ch, $curlOpts);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($body === false || $code !== 200) {
        throw new RuntimeException("Wikidata query failed for {$category} ({$classQid}): HTTP {$code} {$err}");
    }
    @file_put_contents($cacheFile, $body);
    return (string)$body;
}

function load_existing_destinations(mysqli $conn): array {
    $rows = [];
    $res = $conn->query("SELECT id, name, latitude, longitude, source_url FROM destinations");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $qid = '';
            if (preg_match('/(Q\d+)/', (string)($r['source_url'] ?? ''), $m)) {
                $qid = $m[1];
            }
            $r['qid'] = $qid;
            $rows[] = $r;
        }
    }
    return $rows;
}

function compute_all_fields(mysqli $conn, string $now): array {
    // 1. Nearby malls for ALL active destinations (old & new)
    $allDests = [];
    $malls = [];
    $dRes = $conn->query("SELECT id, name, category, latitude, longitude, verification_level FROM destinations WHERE is_active = 1 AND latitude IS NOT NULL AND longitude IS NOT NULL");
    while ($r = $dRes->fetch_assoc()) {
        $allDests[] = $r;
        if (stripos((string)$r['category'], 'mall') !== false) {
            $malls[] = $r;
        }
    }

    $conn->query("DELETE FROM destination_nearby_malls");
    $insMall = $conn->prepare("INSERT INTO destination_nearby_malls (destination_id, mall_destination_id, mall_name, distance_km, rank_order, computed_at) VALUES (?, ?, ?, ?, ?, ?)");
    $mallRows = 0;

    foreach ($allDests as $d) {
        $dLat = (float)$d['latitude'];
        $dLon = (float)$d['longitude'];
        $dId = (int)$d['id'];
        $dists = [];
        foreach ($malls as $m) {
            $mId = (int)$m['id'];
            if ($mId === $dId) {
                continue;
            }
            $km = CandidateDiscovery::haversineMeters($dLat, $dLon, (float)$m['latitude'], (float)$m['longitude']) / 1000.0;
            $dists[] = ['id' => $mId, 'name' => (string)$m['name'], 'km' => round($km, 2)];
        }
        usort($dists, static fn($a, $b) => $a['km'] <=> $b['km']);
        $top3 = array_slice($dists, 0, 3);
        foreach ($top3 as $idx => $tm) {
            $rank = $idx + 1;
            $insMall->bind_param('iisdis', $dId, $tm['id'], $tm['name'], $tm['km'], $rank, $now);
            $insMall->execute();
            $mallRows++;
        }
    }
    $insMall->close();

    // 2. Nearest metro & MTC bus stop ONLY for verification_level='collected' (never touch existing 56!)
    $stops = [];
    $sRes = $conn->query("SELECT stop_id, stop_name, stop_lat, stop_lon FROM transport_stops WHERE stop_lat IS NOT NULL AND stop_lon IS NOT NULL");
    if ($sRes) {
        while ($sr = $sRes->fetch_assoc()) {
            $stops[] = $sr;
        }
    }
    $metroStops = array_filter($stops, static function ($s) {
        $sid = strtoupper((string)$s['stop_id']);
        return str_starts_with($sid, 'CMRL') || str_starts_with($sid, 'METRO');
    });
    $busStops = array_filter($stops, static function ($s) {
        $sid = strtoupper((string)$s['stop_id']);
        return !str_starts_with($sid, 'CMRL') && !str_starts_with($sid, 'METRO');
    });

    $upStop = $conn->prepare("UPDATE destinations SET nearest_metro = ?, nearest_bus_stop = ? WHERE id = ? AND verification_level = 'collected'");
    $updatedCollected = 0;

    foreach ($allDests as $d) {
        if (($d['verification_level'] ?? 'verified') !== 'collected') {
            continue;
        }
        $dLat = (float)$d['latitude'];
        $dLon = (float)$d['longitude'];
        $dId = (int)$d['id'];

        $bestMetro = null;
        $bestMetroDist = INF;
        foreach ($metroStops as $ms) {
            $dist = CandidateDiscovery::haversineMeters($dLat, $dLon, (float)$ms['stop_lat'], (float)$ms['stop_lon']);
            if ($dist < $bestMetroDist) {
                $bestMetroDist = $dist;
                $bestMetro = CandidateDiscovery::cleanStopName((string)$ms['stop_name']) . sprintf(' (~%.0f m)', $dist);
            }
        }

        $bestBus = null;
        $bestBusDist = INF;
        foreach ($busStops as $bs) {
            $dist = CandidateDiscovery::haversineMeters($dLat, $dLon, (float)$bs['stop_lat'], (float)$bs['stop_lon']);
            if ($dist < $bestBusDist) {
                $bestBusDist = $dist;
                $bestBus = CandidateDiscovery::cleanStopName((string)$bs['stop_name']) . sprintf(' (~%.0f m)', $dist);
            }
        }

        $upStop->bind_param('ssi', $bestMetro, $bestBus, $dId);
        $upStop->execute();
        $updatedCollected++;
    }
    $upStop->close();

    return [
        'destinations_total' => count($allDests),
        'mall_count' => count($malls),
        'mall_links_written' => $mallRows,
        'collected_stops_updated' => $updatedCollected,
    ];
}

// =========================================================================
// DISCOVER
// =========================================================================
if (isset($opts['discover'])) {
    $refresh = isset($opts['refresh']);
    $csvPath = (string)($opts['csv'] ?? 'candidates_review.csv');
    $rawAll = [];
    $inBounds = [];

    foreach (CandidateDiscovery::categories() as $qid => $catLabel) {
        try {
            $json = fetch_sparql_cached($qid, $catLabel, $refresh);
            $items = CandidateDiscovery::extractBindings($json, $catLabel);
            echo "Fetched {$catLabel} ({$qid}): " . count($items) . " items\n";
            foreach ($items as $it) {
                $rawAll[] = $it;
                if (CandidateDiscovery::inChennaiBounds((float)$it['latitude'], (float)$it['longitude'])) {
                    $it['score'] = CandidateDiscovery::scoreCandidate($it);
                    $inBounds[] = $it;
                }
            }
            if ($refresh) {
                usleep(1500000); // >=1.5s polite delay between live Wikidata queries
            }
        } catch (Throwable $e) {
            echo "WARN: {$e->getMessage()}\n";
        }
    }

    $existing = load_existing_destinations($conn);
    $deduped = CandidateDiscovery::dedupeCandidates($inBounds, $existing);

    $stmt = $conn->prepare(
        "INSERT INTO candidate_destinations_staging
         (qid, en_label, ta_label, hi_label, description, latitude, longitude, category, sitelinks, has_wikipedia, has_wikivoyage, area, district, source_url, score, is_duplicate, duplicate_of_id, duplicate_reason, approval_status, fetched_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)
         ON DUPLICATE KEY UPDATE
           en_label = VALUES(en_label),
           ta_label = VALUES(ta_label),
           hi_label = VALUES(hi_label),
           description = VALUES(description),
           latitude = VALUES(latitude),
           longitude = VALUES(longitude),
           category = VALUES(category),
           sitelinks = VALUES(sitelinks),
           has_wikipedia = VALUES(has_wikipedia),
           has_wikivoyage = VALUES(has_wikivoyage),
           area = VALUES(area),
           score = VALUES(score),
           is_duplicate = VALUES(is_duplicate),
           duplicate_of_id = VALUES(duplicate_of_id),
           duplicate_reason = VALUES(duplicate_reason),
           fetched_at = VALUES(fetched_at)"
    );

    $dupCount = 0;
    $uniqueCount = 0;
    foreach ($deduped as $c) {
        if (!empty($c['is_duplicate'])) {
            $dupCount++;
        } else {
            $uniqueCount++;
        }
        $stmt->bind_param(
            'sssssddsiiisssdiiss',
            $c['qid'],
            $c['en_label'],
            $c['ta_label'],
            $c['hi_label'],
            $c['description'],
            $c['latitude'],
            $c['longitude'],
            $c['category'],
            $c['sitelinks'],
            $c['has_wikipedia'],
            $c['has_wikivoyage'],
            $c['area'],
            $c['district'],
            $c['source_url'],
            $c['score'],
            $c['is_duplicate'],
            $c['duplicate_of_id'],
            $c['duplicate_reason'],
            $now
        );
        $stmt->execute();
    }
    $stmt->close();

    $exported = CandidateDiscovery::exportCandidatesCsv($deduped, $csvPath);
    echo "\n=== DISCOVERY SUMMARY ===\n";
    echo "retrieved=" . count($rawAll) . "\n";
    echo "in_bounds=" . count($inBounds) . "\n";
    echo "deduped_total=" . count($deduped) . "\n";
    echo "flagged_duplicates={$dupCount}\n";
    echo "unique_candidates={$uniqueCount}\n";
    echo "exported_csv={$exported} ({$csvPath})\n";
    exit(0);
}

// =========================================================================
// PROMOTE FROM APPROVED CSV
// =========================================================================
if (isset($opts['promote-csv'])) {
    $csvPath = (string)$opts['promote-csv'];
    if (!is_file($csvPath)) {
        fwrite(STDERR, "CSV not found: {$csvPath}\n");
        exit(1);
    }
    $fp = fopen($csvPath, 'r');
    $bom = fread($fp, 3);
    if ($bom !== "\xEF\xBB\xBF") {
        rewind($fp);
    }
    $header = fgetcsv($fp);
    if (!is_array($header)) {
        fwrite(STDERR, "Empty CSV: {$csvPath}\n");
        exit(1);
    }
    $promoted = 0;
    $skipped = 0;
    $aliasesCreated = 0;

    while (($cols = fgetcsv($fp)) !== false) {
        $row = array_combine($header, array_pad($cols, count($header), ''));
        $decision = strtolower(trim((string)($row['decision'] ?? '')));
        $qid = trim((string)($row['qid'] ?? ''));
        if ($decision !== 'approve' || $qid === '') {
            if ($decision === 'reject' && $qid !== '') {
                $rSt = $conn->prepare("UPDATE candidate_destinations_staging SET approval_status = 'rejected' WHERE qid = ?");
                $rSt->bind_param('s', $qid);
                $rSt->execute();
                $rSt->close();
            }
            $skipped++;
            continue;
        }
        $sSt = $conn->prepare("SELECT * FROM candidate_destinations_staging WHERE qid = ? LIMIT 1");
        $sSt->bind_param('s', $qid);
        $sSt->execute();
        $cand = $sSt->get_result()->fetch_assoc();
        $sSt->close();

        if (!$cand || !empty($cand['is_duplicate']) || !empty($cand['promoted_destination_id'])) {
            $skipped++;
            continue;
        }

        $overview = trim((string)($cand['description'] ?? ''));
        if ($overview === '') {
            $overview = "{$cand['en_label']} is a {$cand['category']} located in Chennai metropolitan area (collected from Wikidata CC0).";
        }
        $ta = $cand['ta_label'] ?: null;
        $hi = $cand['hi_label'] ?: null;
        $area = $cand['area'] ?: null;
        $srcUrl = (string)$cand['source_url'];
        $tags = strtolower(implode(', ', array_filter([$cand['en_label'], $cand['category'], $area ?? '', 'chennai'])));
        $emptyStr = '';
        $ovSrc = 'Wikidata';
        $ovLic = 'CC0 1.0';
        $verLevel = 'collected';
        $notVer = 'not_verified';

        $ins = $conn->prepare(
            "INSERT INTO destinations
             (name, name_ta, name_hi, city, district, area, category, latitude, longitude, search_tags, overview,
              timings, entry_fee, how_to_reach, best_time_to_visit, things_to_do, safety_tips, nearby_attractions,
              source_url, verified_on, is_active, verification_level, timings_status, entry_fee_status, overview_source, overview_licence)
             VALUES (?, ?, ?, 'Chennai', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?)"
        );
        $ins->bind_param(
            'ssssssddssssssssssssssss',
            $cand['en_label'],
            $ta,
            $hi,
            $cand['district'],
            $area,
            $cand['category'],
            $cand['latitude'],
            $cand['longitude'],
            $tags,
            $overview,
            $emptyStr,
            $emptyStr,
            $emptyStr,
            $emptyStr,
            $emptyStr,
            $emptyStr,
            $emptyStr,
            $srcUrl,
            $today,
            $verLevel,
            $notVer,
            $notVer,
            $ovSrc,
            $ovLic
        );
        if (!$ins->execute()) {
            $ins->close();
            continue;
        }
        $newDestId = (int)$ins->insert_id;
        $ins->close();

        // Aliases
        $aliases = CandidateDiscovery::buildAliases($cand);
        $aIns = $conn->prepare("INSERT IGNORE INTO destination_aliases (destination_id, alias, language) VALUES (?, ?, ?)");
        foreach ($aliases as $al) {
            $aIns->bind_param('iss', $newDestId, $al['alias'], $al['language']);
            if ($aIns->execute() && $aIns->affected_rows > 0) {
                $aliasesCreated++;
            }
        }
        $aIns->close();

        // Mark promoted in staging
        $uSt = $conn->prepare("UPDATE candidate_destinations_staging SET approval_status = 'approved', promoted_destination_id = ? WHERE qid = ?");
        $uSt->bind_param('is', $newDestId, $qid);
        $uSt->execute();
        $uSt->close();

        // Audit row
        $details = json_encode(['category' => $cand['category'], 'score' => (float)$cand['score'], 'aliases' => count($aliases)], JSON_UNESCAPED_UNICODE);
        $aud = $conn->prepare("INSERT INTO destination_expansion_audit (qid, destination_id, action, actor, source_url, details_json, created_at) VALUES (?, ?, 'promoted', ?, ?, ?, ?)");
        $aud->bind_param('sissss', $qid, $newDestId, $actor, $srcUrl, $details, $now);
        $aud->execute();
        $aud->close();

        $promoted++;
    }
    fclose($fp);

    echo "promoted={$promoted}\nskipped={$skipped}\naliases_created={$aliasesCreated}\n";
    exit(0);
}

// =========================================================================
// COMPUTE NEARBY MALLS & NEAREST STOPS
// =========================================================================
if (isset($opts['compute-fields'])) {
    $res = compute_all_fields($conn, $now);
    echo json_encode($res, JSON_PRETTY_PRINT) . "\n";
    exit(0);
}

// =========================================================================
// EXPORT TOP 40 FOR MANUAL VERIFICATION
// =========================================================================
if (isset($opts['export-top40'])) {
    $csvPath = (string)($opts['csv'] ?? 'verify_top_places.csv');
    $q = $conn->query(
        "SELECT d.id, d.name, d.category, d.area, d.verification_level, d.source_url,
                COALESCE(c.score, 90.00) AS rank_score
         FROM destinations d
         LEFT JOIN candidate_destinations_staging c ON c.promoted_destination_id = d.id
         WHERE d.is_active = 1
         ORDER BY (d.verification_level = 'collected') DESC, rank_score DESC, d.name ASC
         LIMIT 40"
    );
    $fp = fopen($csvPath, 'w');
    fputcsv($fp, ['destination_id', 'name', 'category', 'area', 'verification_level', 'timings', 'entry_fee', 'source_url', 'verified_on']);
    $n = 0;
    while ($r = $q->fetch_assoc()) {
        fputcsv($fp, [$r['id'], $r['name'], $r['category'], $r['area'] ?? '', $r['verification_level'], '', '', '', '']);
        $n++;
    }
    fclose($fp);
    echo "exported_top40={$n} ({$csvPath})\n";
    exit(0);
}

// =========================================================================
// IMPORT COMPLETED VERIFICATION CSV
// =========================================================================
if (isset($opts['import-verified'])) {
    $csvPath = (string)$opts['import-verified'];
    if (!is_file($csvPath)) {
        fwrite(STDERR, "CSV not found: {$csvPath}\n");
        exit(1);
    }
    $fp = fopen($csvPath, 'r');
    $bom = fread($fp, 3);
    if ($bom !== "\xEF\xBB\xBF") {
        rewind($fp);
    }
    $header = fgetcsv($fp);
    $upgraded = 0;
    $rejected = 0;

    while (($cols = fgetcsv($fp)) !== false) {
        $row = array_combine($header, array_pad($cols, count($header), ''));
        $destId = (int)($row['destination_id'] ?? 0);
        if ($destId <= 0) continue;

        $val = CandidateDiscovery::validateVerificationRow($row);
        if (!empty($val['skip'])) continue;
        if (empty($val['valid'])) {
            echo "REJECTED #{$destId}: " . implode('; ', $val['errors']) . "\n";
            $rejected++;
            continue;
        }
        $timings = trim((string)$row['timings']);
        $fee = trim((string)$row['entry_fee']);
        $src = trim((string)$row['source_url']);
        $verOn = trim((string)$row['verified_on']);

        $up = $conn->prepare(
            "UPDATE destinations
             SET timings = ?, entry_fee = ?, timings_status = 'verified', entry_fee_status = 'verified', source_url = ?, verified_on = ?
             WHERE id = ?"
        );
        $up->bind_param('ssssi', $timings, $fee, $src, $verOn, $destId);
        $up->execute();
        $updated = $up->affected_rows;
        $up->close();
        if ($updated <= 0) {
            echo "SKIPPED #{$destId}: destination not found or unchanged\n";
            continue;
        }

        $details = json_encode(['timings' => $timings, 'entry_fee' => $fee, 'verified_on' => $verOn], JSON_UNESCAPED_UNICODE);
        $aud = $conn->prepare("INSERT INTO destination_expansion_audit (qid, destination_id, action, actor, source_url, details_json, created_at) VALUES (NULL, ?, 'verified_top_place', ?, ?, ?, ?)");
        $aud->bind_param('issss', $destId, $actor, $src, $details, $now);
        $aud->execute();
        $aud->close();
        $upgraded++;
    }
    fclose($fp);
    echo "upgraded={$upgraded}\nrejected={$rejected}\n";
    exit(0);
}

echo "Usage: php backend/expansion/run_expansion.php [--discover|--promote-csv=PATH|--compute-fields|--export-top40|--import-verified=PATH]\n";
exit(1);
