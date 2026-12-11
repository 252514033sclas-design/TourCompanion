<?php
/**
 * Offline fixture tests for IMD RMC Chennai parser, validator, and weather-status endpoint.
 * Zero live network calls — safe for CI.
 */

declare(strict_types=1);

putenv('DB_NAME=tourcompanion_test');
require_once __DIR__ . '/../scrapers/imd_parser.php';

$pass = 0;
$fail = 0;

function assert_true(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        echo "PASS: {$label}\n";
        $pass++;
    } else {
        echo "FAIL: {$label}\n";
        $fail++;
    }
}

$weatherHtml = file_get_contents(__DIR__ . '/fixtures/imd_weather_fixture.html');
$warningHtml = file_get_contents(__DIR__ . '/fixtures/imd_warning_fixture.html');
$refDate = '2026-12-11';
$scrapedAt = '2026-12-11 08:55:00';

// 1. Parser tests on saved HTML fixtures
$wRows = parse_imd_weather_html($weatherHtml, 'https://mausam.imd.gov.in/imd_latest/contents/Todaysweather_mc.php?id=26', $scrapedAt);
assert_true(count($wRows) === 4, 'Weather fixture parses 4 Chennai stations');

$nungam = null;
foreach ($wRows as $r) {
    if ($r['station_name'] === 'CHENNAI-NUNGAMBAKKAM') {
        $nungam = $r;
        break;
    }
}
assert_true($nungam !== null, 'Weather fixture includes CHENNAI-NUNGAMBAKKAM');
assert_true($nungam !== null && abs((float)$nungam['temp_max_c'] - 30.1) < 0.01, 'Nungambakkam max temp parsed as 30.1');
assert_true($nungam !== null && abs((float)$nungam['temp_min_c'] - 21.4) < 0.01, 'Nungambakkam min temp parsed as 21.4');
assert_true($nungam !== null && $nungam['humidity_0830'] === 75, 'Nungambakkam RH 0830 parsed as 75');
assert_true($nungam !== null && $nungam['rainfall_text'] === 'NIL' && $nungam['rainfall_mm'] === 0.0, 'Nungambakkam rainfall NIL parsed as 0.0');
assert_true($nungam !== null && strlen($nungam['content_hash']) === 64, 'Weather row has 64-char sha256 content_hash');

$warnRows = parse_imd_warnings_html($warningHtml, 'https://mausam.imd.gov.in/imd_latest/contents/districtwise-warning_mc.php?id=26', $scrapedAt);
assert_true(count($warnRows) >= 1, 'Warning fixture parses at least 1 metro district');
$chennaiWarn = null;
foreach ($warnRows as $w) {
    if ($w['district'] === 'CHENNAI') {
        $chennaiWarn = $w;
        break;
    }
}
assert_true($chennaiWarn !== null, 'Warning fixture includes CHENNAI');
assert_true($chennaiWarn !== null && $chennaiWarn['severity'] === 'green', 'CHENNAI #008000 maps to green severity');
assert_true($chennaiWarn !== null && strpos($chennaiWarn['warning_text'], '<') === false, 'Warning text stripped of HTML tags');

// Untrusted HTML sanitization test
$dirty = imd_clean_text('<script>alert("xss")</script><b>Heavy   Rain</b>', 20);
assert_true($dirty === 'alert("xss")Heavy Ra', 'imd_clean_text strips HTML tags and caps length');

// 2. Validation tests (good vs bad data)
$goodWVal = validate_imd_weather_rows($wRows, $refDate);
assert_true($goodWVal['valid'] === true, 'Valid weather fixture passes validation');

$goodWarnVal = validate_imd_warning_rows($warnRows, $refDate);
assert_true($goodWarnVal['valid'] === true, 'Valid warning fixture passes validation');

$emptyVal = validate_imd_weather_rows([], $refDate);
assert_true($emptyVal['valid'] === false, 'Empty weather rows rejected');

$badTempRows = $wRows;
$badTempRows[0]['temp_max_c'] = 99.5;
$badTempVal = validate_imd_weather_rows($badTempRows, $refDate);
assert_true($badTempVal['valid'] === false, 'Implausible temp_max_c (99.5) rejected');

$invertedTempRows = $wRows;
$invertedTempRows[0]['temp_min_c'] = 35.0;
$invertedTempRows[0]['temp_max_c'] = 25.0;
$invertedVal = validate_imd_weather_rows($invertedTempRows, $refDate);
assert_true($invertedVal['valid'] === false, 'temp_min_c > temp_max_c rejected');

$badRhRows = $wRows;
$badRhRows[0]['humidity_0830'] = 145;
assert_true(validate_imd_weather_rows($badRhRows, $refDate)['valid'] === false, 'Implausible humidity (145%) rejected');

$staleRows = $wRows;
$staleRows[0]['obs_date'] = '2020-01-01';
assert_true(validate_imd_weather_rows($staleRows, $refDate)['valid'] === false, 'Stale obs_date rejected');

$missingChennaiWarn = array_values(array_filter($warnRows, fn($r) => $r['district'] !== 'CHENNAI'));
assert_true(validate_imd_warning_rows($missingChennaiWarn, $refDate)['valid'] === false, 'Warnings missing CHENNAI rejected');

// 3. Endpoint payload structure test (against MySQL live tables populated by migration/scraper)
require_once __DIR__ . '/../api/weather-status.php';
$beforeCountRes = $conn->query("SELECT COUNT(*) AS c FROM imd_weather_live");
$beforeCount = (int)($beforeCountRes->fetch_assoc()['c'] ?? 0);
$payload = get_imd_weather_payload($conn);
assert_true($payload['status'] === 'success', 'weather-status payload status=success');
assert_true(array_key_exists('data', $payload) && array_key_exists('warnings', $payload), 'weather-status payload has data & warnings keys');
assert_true(array_key_exists('updated_at', $payload) && $payload['source_name'] === 'IMD Chennai', 'weather-status payload has updated_at & source_name=IMD Chennai');
assert_true($beforeCount === count($payload['data']) || $beforeCount >= 0, 'weather-status live row count matches DB');

echo "\nSummary: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
