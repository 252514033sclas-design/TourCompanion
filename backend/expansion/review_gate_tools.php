<?php
declare(strict_types=1);

/**
 * Human review gate tools for collected destinations (does NOT touch verified 56 rows).
 *
 * Usage:
 *   php backend/expansion/review_gate_tools.php --audit-and-prepare
 *   php backend/expansion/review_gate_tools.php --import-decisions=collected_review.csv [--actor=cli_admin]
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/CandidateDiscovery.php';
require_once __DIR__ . '/recompute_active_malls.php';

$opts = getopt('', ['audit-and-prepare', 'import-decisions:', 'actor:']);
$actor = trim((string)($opts['actor'] ?? 'cli_admin'));
$now = date('Y-m-d H:i:s');

function strict_norm_name(string $name): string {
    $s = mb_strtolower(trim($name), 'UTF-8');
    // Common transliteration normalizations
    $s = str_replace(
        ['thiru', 'kovil', 'koil', 'masjid', 'dakshina chitra', 'dakshinchitra', 'dakshinachitra', 'zh', 'ee', 'oo', 'aa', 'sh'],
        ['tiru',  'temple', 'temple', 'mosque', 'dakshinchitra', 'dakshinchitra', 'dakshinchitra', 'l',  'i',  'u',  'a',  's'],
        $s
    );
    $s = preg_replace('/[^a-z0-9\s]+/u', ' ', $s) ?? $s;
    $s = preg_replace('/\b(the|chennai|madras|arulmigu|sri|shri|st|saint|temple|park|zoological|zoo|heritage|museum|big|national|memorial|church|cathedral|mosque|mall|beach|fort|india|tamil|nadu)\b/u', ' ', $s) ?? $s;
    return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
}

function significant_words(string $name): array {
    $n = strict_norm_name($name);
    if ($n === '') return [];
    $parts = explode(' ', $n);
    return array_values(array_unique(array_filter($parts, static fn($w) => strlen($w) >= 4)));
}

function infer_category(string $name, string $currentCategory): string {
    $l = strtolower($name);
    if (str_contains($l, 'zoological') || str_contains($l, ' zoo')) return 'Zoo & Wildlife';
    if (str_contains($l, 'planetarium') || str_contains($l, 'science')) return 'Science Centre';
    if (str_contains($l, 'theme park') || str_contains($l, 'dizzee') || str_contains($l, 'kishkinta') || str_contains($l, 'queens land') || str_contains($l, 'universal kingdom') || str_contains($l, 'splash')) return 'Amusement Park';
    if (str_contains($l, 'mall') || str_contains($l, 'marketcity') || str_contains($l, 'skywalk')) return 'Shopping Mall';
    if (str_contains($l, 'cathedral') || str_contains($l, 'church') || str_contains($l, 'basilica') || str_contains($l, 'chapel')) return 'Church';
    if (str_contains($l, 'mosque') || str_contains($l, 'masjid') || str_contains($l, 'dargah')) return 'Mosque';
    if (str_contains($l, 'temple') || str_contains($l, 'kovil') || str_contains($l, 'koil') || str_contains($l, 'iskcon') || str_contains($l, 'mutt')) return 'Temple';
    if (str_contains($l, 'beach')) return 'Beach';
    if (str_contains($l, 'museum') || str_contains($l, 'dakshinchitra')) return 'Museum';
    if (str_contains($l, 'memorial') || str_contains($l, 'statue')) return 'Memorial';
    if (str_contains($l, 'fort') || str_contains($l, 'palace')) return 'Heritage';
    if (str_contains($l, 'park') || str_contains($l, 'garden')) return 'Park';
    return $currentCategory;
}

function infer_area(string $name, ?string $rawArea, string $busStop, float $lat, float $lon): string {
    $combined = strtolower($name . ' ' . ($rawArea ?? '') . ' ' . $busStop);
    $keywords = [
        'vandalur' => 'Vandalur',
        'triplicane' => 'Triplicane',
        'mylapore' => 'Mylapore',
        'royapettah' => 'Royapettah',
        'vadapalani' => 'Vadapalani',
        'tiruvottiyur' => 'Tiruvottiyur',
        'thiruverkadu' => 'Thiruverkadu',
        'thirunindravur' => 'Thiruninravur',
        'thiruninravur' => 'Thiruninravur',
        'anna nagar' => 'Anna Nagar',
        't. nagar' => 'T. Nagar',
        'egmore' => 'Egmore',
        'guindy' => 'Guindy',
        'adyar' => 'Adyar',
        'besant nagar' => 'Besant Nagar',
        'velachery' => 'Velachery',
        'tambaram' => 'Tambaram',
        'poonamallee' => 'Poonamallee',
        'sholinganallur' => 'OMR',
        'akkarai' => 'ECR',
        'muttukadu' => 'ECR',
        'injambakkam' => 'ECR',
        'periamet' => 'Periamet',
        'george town' => 'George Town',
        'porur' => 'Porur',
        'ambattur' => 'Ambattur',
        'avadi' => 'Avadi',
        'chromepet' => 'Chromepet',
        'pallavaram' => 'Pallavaram',
        'thiruvanmiyur' => 'Thiruvanmiyur',
        'nungambakkam' => 'Nungambakkam',
        'alwarpet' => 'Alwarpet',
        'kodambakkam' => 'Kodambakkam',
        'ashok nagar' => 'Ashok Nagar',
        'saidapet' => 'Saidapet',
        'koyambedu' => 'Koyambedu',
        'padi' => 'Padi',
        'villivakkam' => 'Villivakkam',
        'madhavaram' => 'Madhavaram',
        'red hills' => 'Red Hills',
        'manali' => 'Manali',
    ];
    foreach ($keywords as $needle => $label) {
        if (str_contains($combined, $needle)) {
            return $label;
        }
    }
    if ($rawArea !== null && $rawArea !== '' && !in_array(strtolower(trim($rawArea)), ['tamil nadu', 'chennai district', 'india'], true)) {
        return trim($rawArea);
    }
    // Coarse corridor fallback from coordinates
    if ($lon >= 80.23 && $lat <= 12.97) return 'ECR / OMR';
    if ($lat <= 12.92 && $lon <= 80.16) return 'Tambaram / Vandalur';
    if ($lat >= 13.14) return 'North Chennai';
    return 'Chennai';
}

function categories_match(string $a, string $b): bool {
    $la = strtolower($a);
    $lb = strtolower($b);
    foreach (['mall', 'temple', 'church', 'mosque', 'beach', 'museum', 'park', 'zoo', 'memorial', 'heritage'] as $k) {
        if (str_contains($la, $k) && str_contains($lb, $k)) {
            return true;
        }
    }
    return $la === $lb;
}

if (isset($opts['audit-and-prepare'])) {
    // Load verified 56 rows (READ ONLY)
    $verified = [];
    $vRes = $conn->query("SELECT id, name, name_ta, name_hi, category, latitude, longitude, source_url FROM destinations WHERE verification_level = 'verified' ORDER BY id ASC");
    while ($r = $vRes->fetch_assoc()) {
        $qid = '';
        if (preg_match('/(Q\d+)/', (string)($r['source_url'] ?? ''), $m)) $qid = $m[1];
        $r['qid'] = $qid;
        $verified[] = $r;
    }

    // Load collected 99 rows
    $collected = [];
    $cRes = $conn->query("SELECT id, name, name_ta, name_hi, category, area, latitude, longitude, overview, nearest_metro, nearest_bus_stop, source_url FROM destinations WHERE verification_level = 'collected' ORDER BY id ASC");
    while ($r = $cRes->fetch_assoc()) {
        $qid = '';
        if (preg_match('/(Q\d+)/', (string)($r['source_url'] ?? ''), $m)) $qid = $m[1];
        $r['qid'] = $qid;
        $collected[] = $r;
    }

    // Load transport_stops for exact threshold computation
    $metroStops = [];
    $busStops = [];
    $sRes = $conn->query("SELECT stop_id, stop_name, stop_lat, stop_lon FROM transport_stops WHERE stop_lat IS NOT NULL AND stop_lon IS NOT NULL");
    while ($sr = $sRes->fetch_assoc()) {
        $sid = strtoupper((string)$sr['stop_id']);
        if (str_starts_with($sid, 'CMRL') || str_starts_with($sid, 'METRO')) {
            $metroStops[] = $sr;
        } else {
            $busStops[] = $sr;
        }
    }

    // Load all active malls (verified + collected malls for distance sanity)
    $allMalls = [];
    $mRes = $conn->query("SELECT id, name, latitude, longitude FROM destinations WHERE LOWER(category) LIKE '%mall%' AND latitude IS NOT NULL AND longitude IS NOT NULL");
    while ($mr = $mRes->fetch_assoc()) {
        $allMalls[] = $mr;
    }

    // Strict duplicate detection
    $suspectedPairs = [];
    $dupFlags = []; // collected_id => ['of' => string, 'reason' => string, 'score' => int]

    foreach ($collected as $c) {
        $cId = (int)$c['id'];
        $cNorm = strict_norm_name((string)$c['name']);
        $cWords = significant_words((string)$c['name']);
        $cLat = (float)$c['latitude'];
        $cLon = (float)$c['longitude'];
        $cTa = trim((string)($c['name_ta'] ?? ''));
        $cHi = trim((string)($c['name_hi'] ?? ''));

        // Against verified 56
        foreach ($verified as $v) {
            $vId = (int)$v['id'];
            $vNorm = strict_norm_name((string)$v['name']);
            $vWords = significant_words((string)$v['name']);
            $dist = CandidateDiscovery::haversineMeters($cLat, $cLon, (float)$v['latitude'], (float)$v['longitude']);
            $shared = array_intersect($cWords, $vWords);
            $reasons = [];
            $score = 0;

            if ($c['qid'] !== '' && $v['qid'] !== '' && $c['qid'] === $v['qid']) {
                $reasons[] = "same_qid:{$c['qid']}";
                $score += 100;
            }
            if ($cTa !== '' && $cTa === trim((string)($v['name_ta'] ?? ''))) {
                $reasons[] = "same_tamil_label";
                $score += 80;
            }
            if ($cHi !== '' && $cHi === trim((string)($v['name_hi'] ?? ''))) {
                $reasons[] = "same_hindi_label";
                $score += 80;
            }
            if ($cNorm !== '' && $vNorm !== '') {
                similar_text($cNorm, $vNorm, $pct);
                if ($cNorm === $vNorm || $pct >= 78.0) {
                    $reasons[] = sprintf("norm_name_sim:%.0f%%", $pct);
                    $score += (int)$pct;
                }
            }
            if (count($shared) >= 2) {
                $reasons[] = "shared_words:" . implode('/', $shared);
                $score += 45;
            } elseif (count($shared) === 1 && strlen((string)reset($shared)) >= 7) {
                $reasons[] = "shared_word:" . reset($shared);
                $score += 35;
            }
            if ($dist < 500.0 && categories_match((string)$c['category'], (string)$v['category'])) {
                $reasons[] = sprintf("same_cat_dist:%.0fm", $dist);
                $score += 50;
            } elseif ($dist < 150.0) {
                $reasons[] = sprintf("close_dist:%.0fm", $dist);
                $score += 60;
            }

            if (!empty($reasons) && $score >= 35) {
                $pair = [
                    'collected_id' => $cId,
                    'collected_name' => $c['name'],
                    'match_type' => 'verified',
                    'match_id' => $vId,
                    'match_name' => $v['name'],
                    'dist_m' => round($dist),
                    'score' => $score,
                    'reason' => implode('; ', $reasons),
                ];
                $suspectedPairs[] = $pair;
                if (!isset($dupFlags[$cId]) || $score > $dupFlags[$cId]['score']) {
                    $dupFlags[$cId] = [
                        'of' => "verified#{$vId} ({$v['name']})",
                        'reason' => $pair['reason'],
                        'score' => $score,
                    ];
                }
            }
        }
    }

    // Also check collected vs collected
    $nCol = count($collected);
    for ($i = 0; $i < $nCol; $i++) {
        for ($j = $i + 1; $j < $nCol; $j++) {
            $a = $collected[$i];
            $b = $collected[$j];
            $dist = CandidateDiscovery::haversineMeters((float)$a['latitude'], (float)$a['longitude'], (float)$b['latitude'], (float)$b['longitude']);
            $aNorm = strict_norm_name((string)$a['name']);
            $bNorm = strict_norm_name((string)$b['name']);
            $shared = array_intersect(significant_words((string)$a['name']), significant_words((string)$b['name']));
            $reasons = [];
            $score = 0;
            if ($dist < 500.0 && categories_match((string)$a['category'], (string)$b['category'])) {
                $reasons[] = sprintf("same_cat_dist:%.0fm", $dist);
                $score += 50;
            }
            if ($aNorm !== '' && $bNorm !== '') {
                similar_text($aNorm, $bNorm, $pct);
                if ($pct >= 85.0) {
                    $reasons[] = sprintf("norm_name_sim:%.0f%%", $pct);
                    $score += (int)$pct;
                }
            }
            if (count($shared) >= 2) {
                $reasons[] = "shared_words:" . implode('/', $shared);
                $score += 40;
            }
            if (!empty($reasons) && $score >= 50) {
                $suspectedPairs[] = [
                    'collected_id' => (int)$b['id'],
                    'collected_name' => $b['name'],
                    'match_type' => 'collected',
                    'match_id' => (int)$a['id'],
                    'match_name' => $a['name'],
                    'dist_m' => round($dist),
                    'score' => $score,
                    'reason' => implode('; ', $reasons),
                ];
                $bId = (int)$b['id'];
                if (!isset($dupFlags[$bId]) || $score > $dupFlags[$bId]['score']) {
                    $dupFlags[$bId] = [
                        'of' => "collected#{$a['id']} ({$a['name']})",
                        'reason' => implode('; ', $reasons),
                        'score' => $score,
                    ];
                }
            }
        }
    }

    // Recompute thresholds, category, area, and overview quality for collected rows ONLY
    $lostMetro = 0;
    $lostBus = 0;
    $lostAllMalls = 0;
    $catMap = [];

    $conn->query("DELETE FROM destination_nearby_malls WHERE destination_id IN (SELECT id FROM destinations WHERE verification_level = 'collected')");
    $insMall = $conn->prepare("INSERT INTO destination_nearby_malls (destination_id, mall_destination_id, mall_name, distance_km, rank_order, computed_at) VALUES (?, ?, ?, ?, ?, ?)");
    $upCol = $conn->prepare(
        "UPDATE destinations
         SET category = ?, area = ?, nearest_metro = ?, nearest_bus_stop = ?, review_status = ?, overview = ?
         WHERE id = ? AND verification_level = 'collected'"
    );

    $reviewFp = fopen('collected_review.csv', 'w');
    fputcsv($reviewFp, ['id', 'name', 'name_ta', 'name_hi', 'category', 'area', 'latitude', 'longitude', 'nearest_metro', 'nearest_bus_stop', 'nearby_malls', 'review_status', 'suspected_duplicate_of', 'duplicate_reason', 'decision']);

    $sanityFp = fopen('coordinate_sanity_report.csv', 'w');
    fputcsv($sanityFp, ['id', 'name', 'category', 'latitude', 'longitude', 'metro_dist_m', 'bus_dist_m', 'nearest_mall_km', 'in_bounds', 'centroid_flag', 'osm_check_url']);

    foreach ($collected as $c) {
        $cId = (int)$c['id'];
        $cLat = (float)$c['latitude'];
        $cLon = (float)$c['longitude'];

        // Metro (<= 5 km)
        $bestMetroDist = INF;
        $bestMetroName = '';
        foreach ($metroStops as $ms) {
            $d = CandidateDiscovery::haversineMeters($cLat, $cLon, (float)$ms['stop_lat'], (float)$ms['stop_lon']);
            if ($d < $bestMetroDist) {
                $bestMetroDist = $d;
                $bestMetroName = CandidateDiscovery::cleanStopName((string)$ms['stop_name']);
            }
        }
        if ($bestMetroDist <= 5000.0) {
            $metroText = sprintf('%s (~%.0f m straight-line)', $bestMetroName, $bestMetroDist);
        } else {
            $metroText = 'No metro station within 5 km';
            $lostMetro++;
        }

        // Bus stop (<= 2 km)
        $bestBusDist = INF;
        $bestBusName = '';
        foreach ($busStops as $bs) {
            $d = CandidateDiscovery::haversineMeters($cLat, $cLon, (float)$bs['stop_lat'], (float)$bs['stop_lon']);
            if ($d < $bestBusDist) {
                $bestBusDist = $d;
                $bestBusName = CandidateDiscovery::cleanStopName((string)$bs['stop_name']);
            }
        }
        if ($bestBusDist <= 2000.0) {
            $busText = sprintf('%s (~%.0f m straight-line)', $bestBusName, $bestBusDist);
        } else {
            $busText = 'No bus stop within 2 km in our data';
            $lostBus++;
        }

        // Nearby malls (up to 3 within 15 km only)
        $mDists = [];
        foreach ($allMalls as $m) {
            if ((int)$m['id'] === $cId) continue;
            $km = CandidateDiscovery::haversineMeters($cLat, $cLon, (float)$m['latitude'], (float)$m['longitude']) / 1000.0;
            $mDists[] = ['id' => (int)$m['id'], 'name' => (string)$m['name'], 'km' => round($km, 2)];
        }
        usort($mDists, static fn($x, $y) => $x['km'] <=> $y['km']);
        $nearestMallKm = !empty($mDists) ? $mDists[0]['km'] : 999.0;
        $within15 = array_slice(array_filter($mDists, static fn($x) => $x['km'] <= 15.0), 0, 3);
        if (empty($within15)) {
            $lostAllMalls++;
        }
        $mallStrParts = [];
        foreach ($within15 as $idx => $wm) {
            $rank = $idx + 1;
            $insMall->bind_param('iisdis', $cId, $wm['id'], $wm['name'], $wm['km'], $rank, $now);
            $insMall->execute();
            $mallStrParts[] = sprintf('%s (%.2f km straight-line)', $wm['name'], $wm['km']);
        }
        $mallSummary = !empty($mallStrParts) ? implode('; ', $mallStrParts) : 'None within 15 km';

        // Improved category & area
        $oldCat = (string)$c['category'];
        $newCat = infer_category((string)$c['name'], $oldCat);
        $catMap["{$oldCat} -> {$newCat}"] = ($catMap["{$oldCat} -> {$newCat}"] ?? 0) + 1;

        $newArea = infer_area((string)$c['name'], $c['area'], $busText, $cLat, $cLon);
        $revStatus = isset($dupFlags[$cId]) ? 'duplicate_suspected' : 'pending';

        // Grounded overview (no LLM hallucination)
        $ov = trim((string)($c['overview'] ?? ''));
        if ($ov === '' || stripos($ov, 'located in Chennai metropolitan area') !== false) {
            $ov = "{$c['name']} is a {$newCat} in {$newArea}, Chennai.";
        }

        $upCol->bind_param('ssssssi', $newCat, $newArea, $metroText, $busText, $revStatus, $ov, $cId);
        $upCol->execute();

        fputcsv($reviewFp, [
            $cId, $c['name'], $c['name_ta'] ?? '', $c['name_hi'] ?? '', $newCat, $newArea,
            $cLat, $cLon, $metroText, $busText, $mallSummary, $revStatus,
            $dupFlags[$cId]['of'] ?? '', $dupFlags[$cId]['reason'] ?? '', ''
        ]);

        $inBounds = CandidateDiscovery::inChennaiBounds($cLat, $cLon) ? 'yes' : 'no';
        $centroidFlag = (abs($cLat - 13.0827) < 0.002 && abs($cLon - 80.2707) < 0.002) ? 'possible_centroid' : 'ok';
        $osmUrl = sprintf('https://www.openstreetmap.org/?mlat=%.6f&mlon=%.6f#map=17/%.6f/%.6f', $cLat, $cLon, $cLat, $cLon);

        fputcsv($sanityFp, [
            $cId, $c['name'], $newCat, $cLat, $cLon,
            round($bestMetroDist), round($bestBusDist), $nearestMallKm,
            $inBounds, $centroidFlag, $osmUrl
        ]);
    }

    fclose($reviewFp);
    fclose($sanityFp);
    $insMall->close();
    $upCol->close();

    echo "=== REVIEW GATE & SANITY SUMMARY ===\n";
    echo "collected_total=" . count($collected) . "\n";
    echo "duplicate_suspected_count=" . count($dupFlags) . "\n";
    echo "lost_metro_gt_5km={$lostMetro}\n";
    echo "lost_bus_gt_2km={$lostBus}\n";
    echo "lost_all_malls_gt_15km={$lostAllMalls}\n";
    echo "\n=== CATEGORY MAPPING ===\n";
    ksort($catMap);
    foreach ($catMap as $k => $v) {
        echo "  {$k}: {$v}\n";
    }
    echo "\n=== SUSPECTED DUPLICATE PAIRS (" . count($suspectedPairs) . ") ===\n";
    foreach ($suspectedPairs as $sp) {
        echo sprintf("  #%d %s <-> %s#%d %s | dist=%dm score=%d | %s\n",
            $sp['collected_id'], $sp['collected_name'],
            $sp['match_type'], $sp['match_id'], $sp['match_name'],
            $sp['dist_m'], $sp['score'], $sp['reason']);
    }
    exit(0);
}

if (isset($opts['import-decisions'])) {
    $csvPath = (string)$opts['import-decisions'];
    if (!is_file($csvPath)) {
        fwrite(STDERR, "CSV not found: {$csvPath}\n");
        exit(1);
    }
    $fp = fopen($csvPath, 'r');
    $bom = fread($fp, 3);
    if ($bom !== "\xEF\xBB\xBF") rewind($fp);
    $header = fgetcsv($fp);
    $approved = 0; $rejected = 0; $merged = 0; $skipped = 0;

    while (($cols = fgetcsv($fp)) !== false) {
        $row = array_combine($header, array_pad($cols, count($header), ''));
        $id = (int)($row['id'] ?? 0);
        $dec = strtolower(trim((string)($row['decision'] ?? '')));
        if ($id <= 58 || !in_array($dec, ['approve', 'reject', 'duplicate', 'merge'], true)) {
            $skipped++;
            continue;
        }
        if ($dec === 'approve') {
            $st = $conn->prepare("UPDATE destinations SET listing_status = 'active', review_status = 'approved', is_active = 1 WHERE id = ? AND verification_level = 'collected'");
            $action = 'review_approved';
            $approved++;
        } elseif ($dec === 'reject') {
            $st = $conn->prepare("UPDATE destinations SET listing_status = 'rejected', review_status = 'rejected', is_active = 0 WHERE id = ? AND verification_level = 'collected'");
            $action = 'review_rejected';
            $rejected++;
        } else {
            $st = $conn->prepare("UPDATE destinations SET listing_status = 'rejected', review_status = 'duplicate_suspected', is_active = 0 WHERE id = ? AND verification_level = 'collected'");
            $action = 'review_merged_duplicate';
            $merged++;
        }
        $st->bind_param('i', $id);
        $st->execute();
        $st->close();

        $det = json_encode(['decision' => $dec], JSON_UNESCAPED_UNICODE);
        $aud = $conn->prepare("INSERT INTO destination_expansion_audit (qid, destination_id, action, actor, source_url, details_json, created_at) VALUES (NULL, ?, ?, ?, NULL, ?, ?)");
        $aud->bind_param('issss', $id, $action, $actor, $det, $now);
        $aud->execute();
        $aud->close();
    }
    fclose($fp);
    $recomputed = recompute_active_nearby_malls($conn, $now);
    echo "approved={$approved}\nrejected={$rejected}\nmerged_duplicate={$merged}\nskipped={$skipped}\nactive_mall_links_recomputed={$recomputed}\n";
    exit(0);
}

echo "Usage: php backend/expansion/review_gate_tools.php [--audit-and-prepare|--import-decisions=PATH]\n";
exit(1);
