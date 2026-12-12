<?php
declare(strict_types=1);

/**
 * Import manual places from manual_places.csv into `destinations` as:
 *   verification_level='collected', listing_status='hidden', review_status='pending', is_active=0.
 * Runs duplicate check, creates aliases, computes nearest metro/bus (with thresholds), and logs audit.
 *
 * Usage:
 *   php backend/expansion/import_manual_places.php --csv=manual_places.csv [--actor=manual_cli]
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/CandidateDiscovery.php';
require_once __DIR__ . '/../helpers/StopNameFormatter.php';

$opts = getopt('', ['csv:', 'actor:']);
$csvPath = (string)($opts['csv'] ?? '');
$actor = trim((string)($opts['actor'] ?? 'manual_cli'));
if ($csvPath === '' || !is_file($csvPath)) {
    fwrite(STDERR, "Usage: php backend/expansion/import_manual_places.php --csv=PATH\n");
    exit(1);
}

$fp = fopen($csvPath, 'r');
$bom = fread($fp, 3);
if ($bom !== "\xEF\xBB\xBF") rewind($fp);
$header = fgetcsv($fp);
if (!is_array($header)) {
    fwrite(STDERR, "Empty CSV: {$csvPath}\n");
    exit(1);
}

// Existing places for duplicate checking
$existing = [];
$eRes = $conn->query("SELECT id, name, latitude, longitude FROM destinations");
while ($er = $eRes->fetch_assoc()) {
    $existing[] = $er;
}

// Stops for nearest metro/bus computation
$metroStops = [];
$busStops = [];
$sRes = $conn->query("SELECT stop_id, stop_name, stop_lat, stop_lon FROM transport_stops WHERE stop_lat IS NOT NULL AND stop_lon IS NOT NULL");
if ($sRes) {
    while ($sr = $sRes->fetch_assoc()) {
        $sid = strtoupper((string)$sr['stop_id']);
        if (str_starts_with($sid, 'CMRL') || str_starts_with($sid, 'METRO')) $metroStops[] = $sr;
        else $busStops[] = $sr;
    }
}

$today = date('Y-m-d');
$now = date('Y-m-d H:i:s');
$inserted = 0;
$flaggedDup = 0;
$skipped = 0;

while (($cols = fgetcsv($fp)) !== false) {
    $row = array_combine($header, array_pad($cols, count($header), ''));
    $name = trim((string)($row['name'] ?? ''));
    if ($name === '' || stripos($name, 'Example Place Name') === 0) {
        $skipped++;
        continue;
    }
    $ta = trim((string)($row['name_ta'] ?? '')) ?: null;
    $hi = trim((string)($row['name_hi'] ?? '')) ?: null;
    $cat = trim((string)($row['category'] ?? 'Tourist Attraction'));
    $area = trim((string)($row['area'] ?? 'Chennai'));
    $lat = (float)($row['latitude'] ?? 0);
    $lon = (float)($row['longitude'] ?? 0);
    $overview = trim((string)($row['overview'] ?? ''));
    $srcUrl = trim((string)($row['source_url'] ?? ''));

    if (!CandidateDiscovery::inChennaiBounds($lat, $lon) || $overview === '') {
        echo "SKIPPED invalid bounds/overview: {$name}\n";
        $skipped++;
        continue;
    }

    // Duplicate check
    $reviewStatus = 'pending';
    $cNorm = CandidateDiscovery::normalizeName($name);
    foreach ($existing as $ex) {
        $dist = CandidateDiscovery::haversineMeters($lat, $lon, (float)$ex['latitude'], (float)$ex['longitude']);
        similar_text($cNorm, CandidateDiscovery::normalizeName((string)$ex['name']), $pct);
        if ($dist < 500.0 || $pct >= 88.0) {
            $reviewStatus = 'duplicate_suspected';
            $flaggedDup++;
            break;
        }
    }

    // Nearest metro (<= 5 km) & bus (<= 2 km)
    $bestM = INF; $bestMName = '';
    foreach ($metroStops as $ms) {
        $d = CandidateDiscovery::haversineMeters($lat, $lon, (float)$ms['stop_lat'], (float)$ms['stop_lon']);
        if ($d < $bestM) { $bestM = $d; $bestMName = StopNameFormatter::clean((string)$ms['stop_name']); }
    }
    $metroText = $bestM <= 5000.0 ? sprintf('%s (~%.0f m straight-line)', $bestMName, $bestM) : 'No metro station within 5 km';

    $bestB = INF; $bestBName = '';
    foreach ($busStops as $bs) {
        $d = CandidateDiscovery::haversineMeters($lat, $lon, (float)$bs['stop_lat'], (float)$bs['stop_lon']);
        if ($d < $bestB) { $bestB = $d; $bestBName = StopNameFormatter::clean((string)$bs['stop_name']); }
    }
    $busText = $bestB <= 2000.0 ? sprintf('%s (~%.0f m straight-line)', $bestBName, $bestB) : 'No bus stop within 2 km in our data';

    $tags = strtolower(implode(', ', array_filter([$name, $cat, $area, 'chennai'])));
    $empty = '';
    $ins = $conn->prepare(
        "INSERT INTO destinations
         (name, name_ta, name_hi, city, district, area, category, latitude, longitude, search_tags, overview,
          timings, entry_fee, how_to_reach, nearest_metro, nearest_bus_stop, best_time_to_visit, things_to_do,
          safety_tips, nearby_attractions, source_url, verified_on, is_active, verification_level, listing_status,
          review_status, timings_status, entry_fee_status, overview_source, overview_licence)
         VALUES (?, ?, ?, 'Chennai', 'Chennai', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 'collected', 'hidden', ?, 'not_verified', 'not_verified', 'Manual', 'Curated')"
    );
    $ins->bind_param(
        'sssssddssssssssssssss',
        $name, $ta, $hi, $area, $cat, $lat, $lon, $tags, $overview,
        $empty, $empty, $empty, $metroText, $busText, $empty, $empty,
        $empty, $empty, $srcUrl, $today, $reviewStatus
    );
    if (!$ins->execute()) {
        $ins->close();
        continue;
    }
    $newId = (int)$ins->insert_id;
    $ins->close();

    // Aliases
    $aliases = CandidateDiscovery::buildAliases(['name' => $name, 'ta_label' => $ta ?? '', 'hi_label' => $hi ?? '']);
    $aSt = $conn->prepare("INSERT IGNORE INTO destination_aliases (destination_id, alias, language) VALUES (?, ?, ?)");
    foreach ($aliases as $al) {
        $aSt->bind_param('iss', $newId, $al['alias'], $al['language']);
        $aSt->execute();
    }
    $aSt->close();

    // Audit
    $det = json_encode(['source' => 'manual_places.csv', 'review_status' => $reviewStatus], JSON_UNESCAPED_UNICODE);
    $aud = $conn->prepare("INSERT INTO destination_expansion_audit (qid, destination_id, action, actor, source_url, details_json, created_at) VALUES (NULL, ?, 'manual_import_pending', ?, ?, ?, ?)");
    $aud->bind_param('issss', $newId, $actor, $srcUrl, $det, $now);
    $aud->execute();
    $aud->close();

    $existing[] = ['id' => $newId, 'name' => $name, 'latitude' => $lat, 'longitude' => $lon];
    $inserted++;
}
fclose($fp);

echo "inserted={$inserted}\nflagged_duplicate={$flaggedDup}\nskipped={$skipped}\n";
