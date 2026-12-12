<?php
declare(strict_types=1);

/**
 * Recompute `destination_nearby_malls` strictly from ACTIVE Shopping Malls (up to 3 within 15 km).
 * Export `category_review.csv` for all collected rows whose category was remapped.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/CandidateDiscovery.php';

$now = date('Y-m-d H:i:s');

function recompute_active_nearby_malls(mysqli $conn, string $now): int {
    $allActive = [];
    $activeMalls = [];
    $res = $conn->query(
        "SELECT id, name, category, latitude, longitude
         FROM destinations
         WHERE is_active = 1 AND listing_status = 'active' AND latitude IS NOT NULL AND longitude IS NOT NULL"
    );
    while ($r = $res->fetch_assoc()) {
        $allActive[] = $r;
        if (stripos((string)$r['category'], 'mall') !== false) {
            $activeMalls[] = $r;
        }
    }

    $conn->query("DELETE FROM destination_nearby_malls");
    $ins = $conn->prepare(
        "INSERT INTO destination_nearby_malls (destination_id, mall_destination_id, mall_name, distance_km, rank_order, computed_at)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    $written = 0;
    foreach ($allActive as $d) {
        $dId = (int)$d['id'];
        $dLat = (float)$d['latitude'];
        $dLon = (float)$d['longitude'];
        $dists = [];
        foreach ($activeMalls as $m) {
            $mId = (int)$m['id'];
            if ($mId === $dId) continue;
            $km = CandidateDiscovery::haversineMeters($dLat, $dLon, (float)$m['latitude'], (float)$m['longitude']) / 1000.0;
            if ($km <= 15.0) {
                $dists[] = ['id' => $mId, 'name' => (string)$m['name'], 'km' => round($km, 2)];
            }
        }
        usort($dists, static fn($a, $b) => $a['km'] <=> $b['km']);
        foreach (array_slice($dists, 0, 3) as $idx => $tm) {
            $rank = $idx + 1;
            $ins->bind_param('iisdis', $dId, $tm['id'], $tm['name'], $tm['km'], $rank, $now);
            $ins->execute();
            $written++;
        }
    }
    $ins->close();
    return $written;
}

if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    $written = recompute_active_nearby_malls($conn, $now);
    echo "active_mall_links_written={$written}\n";

    // Export category_review.csv for all collected rows whose category changed from staging
    $q = $conn->query(
        "SELECT d.id, d.name, c.qid, c.category AS original_wikidata_category, d.category AS remapped_category,
                d.area, d.review_status, d.source_url
         FROM destinations d
         JOIN candidate_destinations_staging c ON c.promoted_destination_id = d.id
         WHERE d.verification_level = 'collected' AND c.category <> d.category
         ORDER BY d.id ASC"
    );
    $fp = fopen('category_review.csv', 'w');
    fputcsv($fp, ['id', 'name', 'qid', 'original_wikidata_category', 'remapped_category', 'area', 'review_status', 'source_url', 'override_category']);
    $remapped = 0;
    while ($r = $q->fetch_assoc()) {
        fputcsv($fp, [$r['id'], $r['name'], $r['qid'], $r['original_wikidata_category'], $r['remapped_category'], $r['area'] ?? '', $r['review_status'], $r['source_url'], '']);
        $remapped++;
    }
    fclose($fp);
    echo "category_review_rows={$remapped} (category_review.csv)\n";
}
