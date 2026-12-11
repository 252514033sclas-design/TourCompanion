<?php
/**
 * Isolated tests for hardened Review & Approval workflow (runs ONLY against tourcompanion_test).
 */

declare(strict_types=1);

putenv('DB_NAME=tourcompanion_test');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../api/destination-sources.php';
require_once __DIR__ . '/../collector/MtcVerificationAdapter.php';

$pass = 0;
$fail = 0;

function ra_assert(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        echo "PASS: {$label}\n";
        $pass++;
    } else {
        echo "FAIL: {$label}\n";
        $fail++;
    }
}

$conn->begin_transaction();

$normalUser = $conn->query("SELECT id, name, is_admin FROM users WHERE is_admin = 0 ORDER BY id ASC LIMIT 1")->fetch_assoc();
if (!$normalUser) {
    $conn->query("INSERT INTO users (name, email, password_hash, is_admin) VALUES ('CI Normal User', 'ci_normal@example.test', 'x', 0)");
    $normalUser = ['id' => $conn->insert_id, 'name' => 'CI Normal User', 'is_admin' => 0];
}
$adminUser = $conn->query("SELECT id, name, is_admin FROM users WHERE is_admin = 1 ORDER BY id ASC LIMIT 1")->fetch_assoc();
if (!$adminUser) {
    $conn->query("INSERT INTO users (name, email, password_hash, is_admin) VALUES ('CI Admin User', 'ci_admin@example.test', 'x', 1)");
    $adminUser = ['id' => $conn->insert_id, 'name' => 'CI Admin User', 'is_admin' => 1];
}

$normalToken = 'Bearer ' . issue_auth_token($normalUser);
$adminToken = 'Bearer ' . issue_auth_token($adminUser);
$today = date('Y-m-d');
$now = date('Y-m-d H:i:s');

// Reset staging & live destination_source_checks cleanly in test DB
$conn->query("DELETE FROM destination_source_checks_staging WHERE destination_id IN (1, 2, 3, 4, 5)");
$conn->query("DELETE FROM destination_source_checks WHERE destination_id IN (1, 2, 3, 4, 5)");

// Ensure dest #1 has differing name_ta and non-empty name_hi for conflict tests
$conn->query("UPDATE destinations SET name_ta = 'மெரினா கடற்கரை', name_hi = 'मरीना बीच', latitude = 13.0541800, longitude = 80.2836800 WHERE id = 1");
// Ensure dest #5 has empty name_hi to test filling missing name
$conn->query("UPDATE destinations SET name_ta = 'பெசன்ட் நகர் கடற்கரை', name_hi = '' WHERE id = 5");

$origDest1 = $conn->query("SELECT * FROM destinations WHERE id = 1")->fetch_assoc();

// Insert staged rows in test DB
$ins = $conn->prepare(
    "INSERT INTO destination_source_checks_staging
     (destination_id, destination_name, wikidata_english_label, tamil_name, hindi_name, lat, lon, stored_lat, stored_lon, distance_m, category, osm_id, wikidata_qid, coord_flagged, diff_summary, validation_result, source_url, licence, attribution, fetched_at, verified_on, approval_status, match_confidence, content_hash)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, 'CC0 1.0', 'Wikidata (CC0)', ?, ?, ?, 'high', ?)"
);

// Row A (dest #1, distance 3m < 500m, tamil differs: 'மெரீனா கடற்கரை' vs 'மெரினா கடற்கரை')
$d1 = 1; $n1 = 'Marina Beach'; $ta1 = 'மெரீனா கடற்கரை'; $hi1 = null; $lat1 = 13.0542; $lon1 = 80.2837; $slat1 = 13.05418; $slon1 = 80.28368; $dist1 = 3; $cat1 = 'Beach'; $q1 = 'Q673659'; $cf1 = 0; $df1 = 'diff'; $vr1 = 'VALID'; $u1 = 'https://www.wikidata.org/wiki/Q673659'; $st1 = 'pending_review'; $h1 = 't_h1';
$ins->bind_param('issssddddisissssssss', $d1, $n1, $n1, $ta1, $hi1, $lat1, $lon1, $slat1, $slon1, $dist1, $cat1, $q1, $cf1, $df1, $vr1, $u1, $now, $today, $st1, $h1);
$ins->execute();
$pendingId = (int)$conn->insert_id;

// Row B (dest #2, flagged_manual_review, dist 3200m)
$d2 = 2; $n2 = 'Kapaleeshwarar Temple'; $ta2 = 'கபாலீஸ்வரர்'; $hi2 = 'कपालीश्वर मंदिर'; $lat2 = 13.0337; $lon2 = 80.2699; $slat2 = 13.0337; $slon2 = 80.2699; $dist2 = 3200; $cat2 = 'Temple'; $q2 = 'Q1587164'; $cf2 = 1; $df2 = 'drift'; $vr2 = 'FLAGGED: coord_drift_3200m'; $u2 = 'https://www.wikidata.org/wiki/Q1587164'; $st2 = 'flagged_manual_review'; $h2 = 't_h2';
$ins->bind_param('issssddddisissssssss', $d2, $n2, $n2, $ta2, $hi2, $lat2, $lon2, $slat2, $slon2, $dist2, $cat2, $q2, $cf2, $df2, $vr2, $u2, $now, $today, $st2, $h2);
$ins->execute();
$flaggedId = (int)$conn->insert_id;

// Row C (dest #3, invalid tamil)
$d3 = 3; $n3 = 'Fort St. George'; $ta3 = 'InvalidLatinTamil'; $hi3 = null; $lat3 = 13.0797; $lon3 = 80.2869; $slat3 = 13.07972; $slon3 = 80.28694; $dist3 = 5; $cat3 = 'History'; $q3 = 'Q1438739'; $cf3 = 0; $df3 = 'bad'; $vr3 = 'VALID'; $u3 = 'https://www.wikidata.org/wiki/Q1438739'; $st3 = 'pending_review'; $h3 = 't_h3';
$ins->bind_param('issssddddisissssssss', $d3, $n3, $n3, $ta3, $hi3, $lat3, $lon3, $slat3, $slon3, $dist3, $cat3, $q3, $cf3, $df3, $vr3, $u3, $now, $today, $st3, $h3);
$ins->execute();
$invalidId = (int)$conn->insert_id;

// Row D (dest #4, for reject)
$d4 = 4; $n4 = 'Government Museum'; $ta4 = 'அரசு அருங்காட்சியகம்'; $hi4 = null; $lat4 = 13.0711; $lon4 = 80.2569; $slat4 = 13.0711; $slon4 = 80.2569; $dist4 = 10; $cat4 = 'Museum'; $q4 = 'Q3536763'; $cf4 = 0; $df4 = 'rej'; $vr4 = 'VALID'; $u4 = 'https://www.wikidata.org/wiki/Q3536763'; $st4 = 'pending_review'; $h4 = 't_h4';
$ins->bind_param('issssddddisissssssss', $d4, $n4, $n4, $ta4, $hi4, $lat4, $lon4, $slat4, $slon4, $dist4, $cat4, $q4, $cf4, $df4, $vr4, $u4, $now, $today, $st4, $h4);
$ins->execute();
$rejectId = (int)$conn->insert_id;

// Row E (dest #5, empty name_hi -> applied; conflicting name_ta -> replace test)
$d5 = 5; $n5 = 'Besant Nagar Beach'; $ta5 = 'எலியட்ஸ் கடற்கரை'; $hi5 = 'एलियट बीच'; $lat5 = 12.9995; $lon5 = 80.2724; $slat5 = 12.999529; $slon5 = 80.272411; $dist5 = 10; $cat5 = 'Beach'; $q5 = 'Q4455449'; $cf5 = 0; $df5 = 'replace'; $vr5 = 'VALID'; $u5 = 'https://www.wikidata.org/wiki/Q4455449'; $st5 = 'pending_review'; $h5 = 't_h5';
$ins->bind_param('issssddddisissssssss', $d5, $n5, $n5, $ta5, $hi5, $lat5, $lon5, $slat5, $slon5, $dist5, $cat5, $q5, $cf5, $df5, $vr5, $u5, $now, $today, $st5, $h5);
$ins->execute();
$replaceId = (int)$conn->insert_id;
$ins->close();

// Auth tests
ra_assert(review_staged_record($conn, ['action' => 'approve', 'staging_id' => $pendingId], null)['http_code'] === 401, 'Auth: missing token -> 401');
ra_assert(review_staged_record($conn, ['action' => 'approve', 'staging_id' => $pendingId], 'Bearer tampered.token')['http_code'] === 401, 'Auth: tampered token -> 401');
ra_assert(review_staged_record($conn, ['action' => 'approve', 'staging_id' => $pendingId], $normalToken)['http_code'] === 403, 'Auth: non-admin user -> 403');
ra_assert(review_staged_record($conn, ['action' => 'approve', 'staging_id' => $pendingId, 'user_id' => $adminUser['id']], $normalToken)['http_code'] === 403, 'Auth: forged user_id in POST body ignored -> still 403');

// Visibility gating before any approval: dest #1 must NOT appear in public destination-sources
$pubBefore = get_destination_sources_payload($conn, 1);
ra_assert(count($pubBefore['destination_checks']) === 0, 'Visibility gating: pending record hidden from public destination-sources');

// Flagged & Invalid checks
ra_assert(review_staged_record($conn, ['action' => 'approve', 'staging_id' => $flaggedId, 'confirm_flagged' => false], $adminToken)['http_code'] === 400, 'Flagged record blocked without confirm_flagged');
ra_assert(review_staged_record($conn, ['action' => 'approve', 'staging_id' => $invalidId], $adminToken)['http_code'] === 422, 'Invalid Tamil rejected with 422');
ra_assert(review_staged_record($conn, ['action' => 'reject', 'staging_id' => $rejectId], $adminToken)['http_code'] === 200, 'Admin can reject pending record');

// Name conflict: existing differs + default keep-existing chosen; coords must remain untouched!
$app1 = review_staged_record($conn, ['action' => 'approve', 'staging_id' => $pendingId, 'name_ta_choice' => 'keep'], $adminToken);
$after1 = $conn->query("SELECT * FROM destinations WHERE id = 1")->fetch_assoc();
ra_assert($app1['http_code'] === 200, 'Admin approval returns 200');
ra_assert($after1['name_ta'] === 'மெரினா கடற்கரை', 'Name conflict (keep): existing name_ta preserved');
ra_assert($after1['name_hi'] === $origDest1['name_hi'], 'Empty hindi_name did not overwrite existing name_hi');
ra_assert((float)$after1['latitude'] === (float)$origDest1['latitude'] && (float)$after1['longitude'] === (float)$origDest1['longitude'], 'Coordinates untouched on normal approval');

// Visibility gating AFTER approval: dest #1 now appears
$pubAfter = get_destination_sources_payload($conn, 1);
ra_assert(count($pubAfter['destination_checks']) === 1, 'Visibility gating: approved record visible in destination-sources');

// Double approval blocked (409)
ra_assert(review_staged_record($conn, ['action' => 'approve', 'staging_id' => $pendingId], $adminToken)['http_code'] === 409, 'Already-approved record blocked (409)');

// Name conflict: replace chosen + empty name_hi filled
$app5 = review_staged_record($conn, ['action' => 'approve', 'staging_id' => $replaceId, 'name_ta_choice' => 'replace'], $adminToken);
$after5 = $conn->query("SELECT * FROM destinations WHERE id = 5")->fetch_assoc();
ra_assert($app5['http_code'] === 200 && $after5['name_ta'] === 'எலியட்ஸ் கடற்கரை' && $after5['name_hi'] === 'एलियट बीच', 'Name conflict (replace) & empty name_hi filled');

// Separate apply_coordinates action
ra_assert(review_staged_record($conn, ['action' => 'apply_coordinates', 'staging_id' => $pendingId, 'confirm_coordinates' => false], $adminToken)['http_code'] === 400, 'apply_coordinates requires confirm_coordinates=true');
ra_assert(review_staged_record($conn, ['action' => 'apply_coordinates', 'staging_id' => $flaggedId, 'confirm_coordinates' => true], $adminToken)['http_code'] === 400, 'apply_coordinates rejects delta >= 500m / flagged');
$coordRes = review_staged_record($conn, ['action' => 'apply_coordinates', 'staging_id' => $pendingId, 'confirm_coordinates' => true], $adminToken);
ra_assert($coordRes['http_code'] === 200, 'apply_coordinates succeeds when confirmed & delta < 500m');

// Audit check
$auditRow = $conn->query("SELECT * FROM destination_approval_audit WHERE staging_id = {$pendingId} AND action = 'apply_coordinates' ORDER BY id DESC LIMIT 1")->fetch_assoc();
ra_assert($auditRow !== null && (int)$auditRow['approved_by_user_id'] === (int)$adminUser['id'], 'Audit row recorded for coordinate update');

// MTC suffix normalization check (15+ routes)
$samples = [
    '101X CT7' => '101X', '21 CT5' => '21', '553K ET' => '553K', '154 CT5' => '154',
    '7K R1' => '7K', 'CU2 CT2' => 'CU2', '578Et CT1' => '578ET', '113 CT' => '113',
    '27B LSS' => '27B', '29C AC' => '29C', '47A' => '47A', '5C DELUXE' => '5C',
    '1A CT1' => '1A', '18A EXP' => '18A', 'M70 CT' => 'M70',
];
$normOk = true;
foreach ($samples as $in => $exp) {
    if (MtcVerificationAdapter::normalizeRouteCode($in) !== $exp) {
        $normOk = false;
    }
}
ra_assert($normOk && count($samples) >= 15, 'MTC suffix normalization passes on 15 routes');

$conn->rollback();

echo "\nSummary: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
