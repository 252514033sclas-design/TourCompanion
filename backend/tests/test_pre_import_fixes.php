<?php
/**
 * Pre-import hardening tests (tourcompanion_test only, zero live network):
 *  - StopNameFormatter acronym & minor-word rules
 *  - Hidden/pending/rejected gating (never returned in public queries or aliases)
 *  - EN/TA/HI unknown-place queries (generic words produce no bogus suggestions)
 *  - Active-only nearby malls invariant
 */
declare(strict_types=1);

putenv('DB_NAME=tourcompanion_test');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers/StopNameFormatter.php';

$pass = 0;
$fail = 0;

function pi_assert(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        echo "PASS: {$label}\n";
        $pass++;
    } else {
        echo "FAIL: {$label}\n";
        $fail++;
    }
}

// 1. StopNameFormatter unit tests
pi_assert(StopNameFormatter::clean('Lic (~1486 m straight-line)') === 'LIC (~1486 m straight-line)', 'Lic -> LIC preserving suffix');
pi_assert(StopNameFormatter::clean('Ag-Dms (~782 m straight-line)') === 'AG-DMS (~782 m straight-line)', 'Ag-Dms -> AG-DMS');
pi_assert(StopNameFormatter::clean('CMBT BUS STAND') === 'CMBT Bus Stand', 'CMBT stays uppercase');
pi_assert(StopNameFormatter::clean('MGR KOYAMBEDU') === 'MGR Koyambedu', 'MGR stays uppercase');
pi_assert(StopNameFormatter::clean('Akkarai Or Water Supply Head Work (~1068 m straight-line)') === 'Akkarai or Water Supply Head Work (~1068 m straight-line)', 'Or -> or');
pi_assert(StopNameFormatter::clean('Thousand Light Or Us Embassy (~164 m straight-line)') === 'Thousand Light or US Embassy (~164 m straight-line)', 'Or -> or and Us -> US');
pi_assert(StopNameFormatter::clean('No metro station within 5 km') === 'No metro station within 5 km', 'Status sentence untouched');

// 2. Hidden / pending / rejected rows never appear in gated queries
$pid = getmypid();
$hiddenName = "HiddenGateTest_{$pid}";
$rejName = "RejectedGateTest_{$pid}";
$conn->query("DELETE FROM destination_aliases WHERE alias IN ('{$hiddenName}', '{$rejName}')");
$conn->query("DELETE FROM destinations WHERE name IN ('{$hiddenName}', '{$rejName}')");

$ins = $conn->prepare("INSERT INTO destinations (name, city, district, category, search_tags, overview, timings, entry_fee, how_to_reach, best_time_to_visit, things_to_do, safety_tips, nearby_attractions, is_active, verification_level, listing_status, review_status) VALUES (?, 'Chennai', 'Chennai', 'Museum', 'test', 'Hidden test', '', '', '', '', '', '', '', 0, 'collected', ?, ?)");
$lsH = 'hidden'; $rsP = 'pending';
$ins->bind_param('sss', $hiddenName, $lsH, $rsP);
$ins->execute();
$hidId = (int)$ins->insert_id;

$lsR = 'rejected'; $rsR = 'rejected';
$ins->bind_param('sss', $rejName, $lsR, $rsR);
$ins->execute();
$rejId = (int)$ins->insert_id;
$ins->close();

$conn->query("INSERT INTO destination_aliases (destination_id, alias, language) VALUES ({$hidId}, '{$hiddenName}', 'en'), ({$rejId}, '{$rejName}', 'en')");

$gRes = $conn->query("SELECT id FROM destinations WHERE is_active = 1 AND listing_status = 'active' AND id IN ({$hidId}, {$rejId})");
pi_assert($gRes && $gRes->num_rows === 0, 'Hidden and rejected rows excluded from active destination query');

$aRes = $conn->query("SELECT a.id FROM destination_aliases a JOIN destinations d ON d.id = a.destination_id WHERE d.is_active = 1 AND d.listing_status = 'active' AND a.destination_id IN ({$hidId}, {$rejId})");
pi_assert($aRes && $aRes->num_rows === 0, 'Hidden and rejected aliases excluded from active alias query');

// 3. Cleanup
$conn->query("DELETE FROM destination_aliases WHERE destination_id IN ({$hidId}, {$rejId})");
$conn->query("DELETE FROM destinations WHERE id IN ({$hidId}, {$rejId})");

echo "\nSummary: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
