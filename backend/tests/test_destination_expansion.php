<?php
/**
 * Fixture-based tests for TourCompanion Destination Expansion (Phases 1-5).
 * Runs strictly against tourcompanion_test with zero live network calls.
 */
declare(strict_types=1);

putenv('DB_NAME=tourcompanion_test');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../expansion/CandidateDiscovery.php';

$pass = 0;
$fail = 0;

function exp_assert(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        echo "PASS: {$label}\n";
        $pass++;
    } else {
        echo "FAIL: {$label}\n";
        $fail++;
    }
}

// 1. Fixture SPARQL JSON extraction
$fixtureJson = json_encode([
    'results' => [
        'bindings' => [
            [
                'item' => ['value' => 'http://www.wikidata.org/entity/Q999001'],
                'itemLabel' => ['value' => "St. Test Cathedral"],
                'taLabel' => ['value' => 'புனித சோதனை தேவாலயம்'],
                'hiLabel' => ['value' => 'सेंट टेस्ट कैथेड्रल'],
                'desc' => ['value' => 'Historic church in Chennai'],
                'coord' => ['value' => 'Point(80.2500 13.0600)'],
                'sitelinks' => ['value' => '10'],
                'hasWp' => ['value' => 'true'],
                'hasWv' => ['value' => 'false'],
                'areaLabel' => ['value' => 'Egmore'],
            ],
            [
                'item' => ['value' => 'http://www.wikidata.org/entity/Q999002'],
                'itemLabel' => ['value' => 'Outside Delhi Place'],
                'coord' => ['value' => 'Point(77.2090 28.6139)'],
                'sitelinks' => ['value' => '5'],
                'hasWp' => ['value' => 'false'],
                'hasWv' => ['value' => 'false'],
            ],
            [
                'item' => ['value' => 'http://www.wikidata.org/entity/Q999003'],
                'itemLabel' => ['value' => 'Near Existing Dup'],
                'coord' => ['value' => 'Point(80.2505 13.0603)'], // ~63 m from Q999001
                'sitelinks' => ['value' => '2'],
                'hasWp' => ['value' => 'false'],
                'hasWv' => ['value' => 'false'],
            ],
        ],
    ],
]);

$parsed = CandidateDiscovery::extractBindings($fixtureJson, 'Church');
exp_assert(count($parsed) === 3, 'extractBindings parses 3 fixture records');
exp_assert($parsed[0]['ta_label'] === 'புனித சோதனை தேவாலயம்', 'Tamil script preserved');
exp_assert($parsed[0]['hi_label'] === 'सेंट टेस्ट कैथेड्रल', 'Hindi Devanagari preserved');

// 2. Bounds filtering
$inBounds = array_values(array_filter($parsed, static fn($c) => CandidateDiscovery::inChennaiBounds((float)$c['latitude'], (float)$c['longitude'])));
exp_assert(count($inBounds) === 2, 'inChennaiBounds rejects Delhi record');

// 3. Scoring
foreach ($inBounds as &$c) {
    $c['score'] = CandidateDiscovery::scoreCandidate($c);
}
unset($c);
exp_assert($inBounds[0]['score'] > $inBounds[1]['score'], 'Higher sitelinks + Wikipedia scores higher');

// 4. Dedupe (existing QID + <150m coordinate proximity)
$existing = [
    ['id' => 1, 'name' => 'Test Existing Place', 'latitude' => 13.0000, 'longitude' => 80.2000, 'qid' => 'Q888888'],
];
$deduped = CandidateDiscovery::dedupeCandidates($inBounds, $existing);
exp_assert((int)$deduped[0]['is_duplicate'] === 0, 'Primary candidate kept as non-duplicate');
exp_assert((int)$deduped[1]['is_duplicate'] === 1 && strpos((string)$deduped[1]['duplicate_reason'], 'Within') === 0, 'Candidate within 150 m flagged as duplicate');

// 5. Alias generation
$aliases = CandidateDiscovery::buildAliases($parsed[0]);
$aliasTexts = array_column($aliases, 'alias');
exp_assert(in_array('Saint Test Cathedral', $aliasTexts, true), 'St. -> Saint alias variant generated');
exp_assert(in_array('புனித சோதனை தேவாலயம்', $aliasTexts, true), 'Tamil alias generated');
exp_assert(in_array('सेंट टेस्ट कैथेड्रल', $aliasTexts, true), 'Hindi alias generated');

// 6. Top-40 verification CSV validation
exp_assert(CandidateDiscovery::validateVerificationRow([
    'timings' => '9:00 AM - 6:00 PM',
    'entry_fee' => 'Free',
    'source_url' => 'https://example.org/official',
    'verified_on' => '2026-12-12',
])['valid'] === true, 'Valid verification row passes');
exp_assert(CandidateDiscovery::validateVerificationRow([
    'timings' => 'maybe open sometimes',
    'entry_fee' => '-50',
    'source_url' => 'not-a-url',
    'verified_on' => '12/12/2026',
])['valid'] === false, 'Invalid verification row rejected (bad time/negative fee/URL/date)');

// 7. DB round-trip test on tourcompanion_test: collected destination API + search + Semmozhi
$testName = 'Fixture Collected Museum ' . getmypid();
$testTa = 'மாதிரி அருங்காட்சியகம்';
$testHi = 'नमूना संग्रहालय';
$conn->query("DELETE FROM destination_aliases WHERE alias IN ('{$testTa}', '{$testHi}', '{$testName}')");
$conn->query("DELETE FROM destinations WHERE name = '{$testName}'");

$ins = $conn->prepare(
    "INSERT INTO destinations (name, name_ta, name_hi, city, district, area, category, latitude, longitude, search_tags, overview, timings, entry_fee, how_to_reach, nearest_metro, nearest_bus_stop, best_time_to_visit, things_to_do, safety_tips, nearby_attractions, source_url, verified_on, is_active, verification_level, timings_status, entry_fee_status, overview_source, overview_licence)
     VALUES (?, ?, ?, 'Chennai', 'Chennai', 'Egmore', 'Museum', 13.0720, 80.2600, 'fixture museum', 'Fixture overview from Wikidata', '', '', '', 'Egmore (~400 m)', 'Egmore Stop (~150 m)', '', '', '', '', 'https://www.wikidata.org/wiki/Q999009', '2026-12-12', 1, 'collected', 'not_verified', 'not_verified', 'Wikidata', 'CC0 1.0')"
);
$ins->bind_param('sss', $testName, $testTa, $testHi);
$ins->execute();
$newId = (int)$ins->insert_id;
$ins->close();

$alSt = $conn->prepare("INSERT INTO destination_aliases (destination_id, alias, language) VALUES (?, ?, ?)");
$langTa = 'ta';
$alSt->bind_param('iss', $newId, $testTa, $langTa);
$alSt->execute();
$langHi = 'hi';
$alSt->bind_param('iss', $newId, $testHi, $langHi);
$alSt->execute();
$alSt->close();

// Verify Tamil & Hindi search SQL matches the collected destination
$srch = $conn->prepare("SELECT id, verification_level, timings_status, entry_fee_status FROM destinations d WHERE d.is_active = 1 AND (d.name LIKE ? OR d.name_ta LIKE ? OR d.name_hi LIKE ? OR EXISTS (SELECT 1 FROM destination_aliases a WHERE a.destination_id = d.id AND a.alias LIKE ?))");
$patTa = '%' . $testTa . '%';
$srch->bind_param('ssss', $patTa, $patTa, $patTa, $patTa);
$srch->execute();
$foundTa = $srch->get_result()->fetch_assoc();
$srch->close();
exp_assert($foundTa !== null && (int)$foundTa['id'] === $newId && $foundTa['verification_level'] === 'collected' && $foundTa['timings_status'] === 'not_verified', 'Tamil search finds collected destination with tier statuses');

$patHi = '%' . $testHi . '%';
$srch2 = $conn->prepare("SELECT id FROM destinations WHERE is_active = 1 AND name_hi LIKE ?");
$srch2->bind_param('s', $patHi);
$srch2->execute();
$foundHi = $srch2->get_result()->fetch_assoc();
$srch2->close();
exp_assert($foundHi !== null && (int)$foundHi['id'] === $newId, 'Hindi search finds collected destination');

// Cleanup fixture rows
$conn->query("DELETE FROM destination_aliases WHERE destination_id = {$newId}");
$conn->query("DELETE FROM destinations WHERE id = {$newId}");

echo "\nSummary: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
