<?php
/**
 * Offline fixture & unit tests for Phase A-E data collection pipeline.
 * Zero live network calls — safe for CI.
 */

declare(strict_types=1);

putenv('DB_NAME=tourcompanion_test');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../collector/CollectorRunner.php';
require_once __DIR__ . '/../collector/WikidataDestinationAdapter.php';
require_once __DIR__ . '/../collector/WikivoyageTourismAdapter.php';
require_once __DIR__ . '/../collector/MtcVerificationAdapter.php';
require_once __DIR__ . '/../api/data-sources.php';
require_once __DIR__ . '/../api/destination-sources.php';

$pass = 0;
$fail = 0;

function p_assert(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        echo "PASS: {$label}\n";
        $pass++;
    } else {
        echo "FAIL: {$label}\n";
        $fail++;
    }
}

// 1. robots.txt disallow & runner skip test
p_assert(collector_check_robots_txt("User-agent: *\nDisallow: /\n", '/') === false, 'robots.txt Disallow: / blocks crawling');
p_assert(collector_check_robots_txt("User-agent: *\nDisallow: \n", '/destinations') === true, 'robots.txt empty Disallow allows crawling');

class DummyBlockedAdapter implements SourceAdapterInterface {
    public function getSourceId(): string { return 'dummy_blocked'; }
    public function getSourceMeta(): array {
        return [
            'source_id' => 'dummy_blocked',
            'name' => 'Dummy Blocked Test',
            'owner' => 'Test',
            'url' => 'https://example.invalid/',
            'licence_name' => 'None',
            'licence_url' => null,
            'attribution_text' => 'None',
            'robots_result' => 'Pending',
            'terms_checked_on' => date('Y-m-d'),
            'terms_notes' => 'Test',
            'is_allowed' => 1,
        ];
    }
    public function fetch(): array { throw new RuntimeException('Should not fetch when disallowed'); }
    public function extract(array $raw): array { return []; }
    public function normalize(array $extracted): array { return []; }
    public function validate(array $normalized): array { return ['valid' => true, 'errors' => []]; }
    public function toStaging(mysqli $conn, array $normalized): array { return []; }
    public function publish(mysqli $conn, array $normalized): int { return 0; }
}

$runner = new CollectorRunner();
$skipRes = $runner->run($conn, new DummyBlockedAdapter(), "User-agent: *\nDisallow: /\n", '/');
p_assert($skipRes['status'] === 'skipped' && $skipRes['published'] === 0, 'CollectorRunner skips adapter when robots.txt disallows');
// Clean up dummy test row from sources & scrape_runs
$conn->query("DELETE FROM sources WHERE source_id = 'dummy_blocked'");
$conn->query("DELETE FROM scrape_runs WHERE source_name = 'Dummy Blocked Test'");

// 2. Wikidata adapter offline fixture & validation tests
$wd = new WikidataDestinationAdapter($conn);
p_assert(WikidataDestinationAdapter::isInsideChennaiBounds(13.0541, 80.2836) === true, 'Marina Beach coords inside Chennai bounds');
p_assert(WikidataDestinationAdapter::isInsideChennaiBounds(28.6139, 77.2090) === false, 'Delhi coords flagged outside Chennai bounds');
p_assert(WikidataDestinationAdapter::haversineMeters(13.0541, 80.2836, 13.0545, 80.2840) < 100, 'Haversine computes close distance accurately');

$wdRaw = [
    'destinations' => [
        ['id' => 1, 'name' => 'Marina Beach', 'category' => 'Beach', 'latitude' => 13.05418, 'longitude' => 80.28368],
    ],
    'bindings' => [
        [
            'item' => ['value' => 'http://www.wikidata.org/entity/Q12345'],
            'itemLabel' => ['value' => 'Marina Beach'],
            'taLabel' => ['value' => 'மெரினா கடற்கரை'],
            'hiLabel' => ['value' => 'मरीना बीच'],
            'coord' => ['value' => 'Point(80.2837 13.0542)'],
        ],
    ],
];
$wdExt = $wd->extract($wdRaw);
$wdNorm = $wd->normalize($wdExt);
p_assert(count($wdNorm) === 1 && $wdNorm[0]['tamil_name'] === 'மெரினா கடற்கரை', 'Wikidata extracts & keeps valid Tamil script');
p_assert($wdNorm[0]['hindi_name'] === 'मरीना बीच' && $wdNorm[0]['coord_flagged'] === 0, 'Wikidata keeps valid Hindi script & unflagged close coord');
p_assert($wd->validate($wdNorm)['valid'] === true, 'Wikidata valid fixture passes validation');
p_assert($wd->validate([])['valid'] === false, 'Wikidata empty rows rejected');

$badScript = $wd->normalize([[
    'destination_id' => 1,
    'destination_name' => 'Marina Beach',
    'stored_lat' => 13.054,
    'stored_lon' => 80.283,
    'tamil_name' => 'EnglishOnlyName',
    'hindi_name' => 'EnglishOnlyHindi',
    'lat' => 28.61,
    'lon' => 77.20,
    'category' => 'Beach',
    'osm_id' => null,
    'wikidata_qid' => 'Q999',
    'source_url' => 'https://www.wikidata.org/wiki/Q999',
    'fetched_at' => '2026-12-11 10:00:00',
]]);
p_assert($wd->validate($badScript)['valid'] === false, 'Wikidata validation rejects wrong script & out-of-bounds coords');

// 3. Wikivoyage adapter fixture tests
$wv = new WikivoyageTourismAdapter();
$wvClean = WikivoyageTourismAdapter::cleanSectionHtml('<span class="mw-editsection">[edit]</span><script>bad()</script><p>November to February is pleasant in Chennai.</p>', 200);
p_assert(strpos($wvClean, '<') === false && strpos($wvClean, 'bad()') === false, 'Wikivoyage strips HTML and scripts');
p_assert($wv->validate([['note_type' => 'best_time', 'note_text' => 'Too short']])['valid'] === false, 'Wikivoyage rejects overly short notes');

// 4. MTC adapter fixture tests
$mtcOpts = MtcVerificationAdapter::parseOriginOptions('<option value="0">--Select--</option><option value="ANNA NAGAR EAST">ANNA NAGAR EAST</option><option value="POONAMALLEE">POONAMALLEE</option>');
p_assert(count($mtcOpts) === 2 && $mtcOpts[0] === 'ANNA NAGAR EAST', 'MTC parses origin options cleanly');
$mtc = new MtcVerificationAdapter($conn, 3);
p_assert($mtc->validate([])['valid'] === false, 'MTC rejects empty route verification set');

// 5. Endpoint payload tests (ensure deterministic fixtures exist on fresh CI DB)
$fixtureSources = [
    ['imd_chennai', 'IMD RMC Chennai', 'India Meteorological Department', 'https://mausam.imd.gov.in/', 'Public Domain / Government', 'Allowed', 'Source: IMD RMC Chennai', '2026-12-01'],
    ['wikidata_destinations', 'Wikidata SPARQL', 'Wikidata / Wikimedia', 'https://www.wikidata.org/', 'CC0 1.0', 'Allowed', 'Source: Wikidata (CC0 1.0)', '2026-12-01'],
    ['wikivoyage_chennai', 'Wikivoyage Chennai', 'Wikivoyage / Wikimedia', 'https://en.wikivoyage.org/wiki/Chennai', 'CC BY-SA 4.0', 'Allowed', 'Source: Wikivoyage (CC BY-SA 4.0)', '2026-12-01'],
    ['mtc_chennai', 'MTC Chennai', 'Metropolitan Transport Corporation', 'https://mtcbus.tn.gov.in/', 'Public Reference', 'Allowed', 'Source: MTC Chennai', '2026-12-01'],
];
$srcStmt = $conn->prepare(
    "INSERT IGNORE INTO sources (source_id, name, owner, url, licence_name, robots_result, terms_checked_on, terms_notes, attribution_text, is_allowed)
     VALUES (?, ?, ?, ?, ?, ?, ?, 'CI deterministic test fixture', ?, 1)"
);
foreach ($fixtureSources as $fs) {
    $srcStmt->bind_param('ssssssss', $fs[0], $fs[1], $fs[2], $fs[3], $fs[4], $fs[5], $fs[7], $fs[6]);
    $srcStmt->execute();
}
$srcStmt->close();

$chkCntRow = $conn->query("SELECT COUNT(*) AS c FROM destination_source_checks WHERE approval_status = 'approved'")->fetch_assoc();
if ((int)($chkCntRow['c'] ?? 0) === 0) {
    $conn->query(
        "INSERT IGNORE INTO destination_source_checks
         (destination_id, destination_name, wikidata_english_label, tamil_name, hindi_name, lat, lon, stored_lat, stored_lon, distance_m, category, wikidata_qid, coord_flagged, diff_summary, validation_result, source_url, licence, attribution, fetched_at, verified_on, approval_status, match_confidence, content_hash)
         VALUES
         (1, 'Marina Beach', 'Marina Beach', 'மெரினா கடற்கரை', 'मरीना बीच', 13.0500000, 80.2824000, 13.0500000, 80.2824000, 0, 'Beach', 'Q1185469', 0, 'Matched', 'VALID', 'https://www.wikidata.org/wiki/Q1185469', 'CC0 1.0', 'Wikidata (CC0 1.0)', NOW(), CURDATE(), 'approved', 'high', SHA2('fixture-marina-check', 256))"
    );
}

$noteCntRow = $conn->query("SELECT COUNT(*) AS c FROM destination_notes")->fetch_assoc();
if ((int)($noteCntRow['c'] ?? 0) === 0) {
    $conn->query(
        "INSERT INTO destination_notes
         (destination_id, destination_name, note_type, note_text, source_name, source_url, licence, attribution, fetched_at, content_hash)
         VALUES
         (1, 'Marina Beach', 'best_time', 'November to February offers cooler evenings along Chennai beaches.', 'Wikivoyage', 'https://en.wikivoyage.org/wiki/Chennai', 'CC BY-SA 4.0', 'Wikivoyage (CC BY-SA 4.0)', NOW(), SHA2('fixture-marina-note', 256))"
    );
}

$ds = get_data_sources_payload($conn);
p_assert($ds['status'] === 'success' && count($ds['sources']) >= 4, 'data-sources.php payload lists registered sources');

$destSrc = get_destination_sources_payload($conn);
p_assert($destSrc['status'] === 'success' && count($destSrc['destination_checks']) >= 1 && count($destSrc['notes']) >= 1, 'destination-sources.php payload returns checks and notes');

echo "\nSummary: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
