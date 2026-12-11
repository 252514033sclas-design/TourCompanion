<?php
/**
 * Comprehensive offline fixture tests for the Wikidata SPARQL collection pipeline.
 * Zero live network calls — safe for CI.
 */

declare(strict_types=1);

putenv('DB_NAME=tourcompanion_test');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../collector/CollectorRunner.php';
require_once __DIR__ . '/../collector/WikidataDestinationAdapter.php';

$pass = 0;
$fail = 0;

function wd_assert(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        echo "PASS: {$label}\n";
        $pass++;
    } else {
        echo "FAIL: {$label}\n";
        $fail++;
    }
}

$today = date('Y-m-d');
$now = date('Y-m-d H:i:s');

// 1. Successful API response (from saved JSON fixture)
$fixtureJson = file_get_contents(__DIR__ . '/fixtures/wikidata_sparql_fixture.json');
$bindings = WikidataDestinationAdapter::parseSparqlResponse($fixtureJson);
wd_assert(count($bindings) === 2, 'Successful SPARQL JSON fixture parses 2 bindings');

$adapter = new WikidataDestinationAdapter($conn, 56);
$raw = [
    'destinations' => [
        [
            'id' => 1, 'name' => 'Marina Beach', 'name_ta' => 'மெரினா கடற்கரை', 'name_hi' => 'मरीना बीच',
            'category' => 'Beach', 'latitude' => 13.05418, 'longitude' => 80.28368, 'aliases' => [],
        ],
    ],
    'bindings' => $bindings,
];
$ext = $adapter->extract($raw);
$norm = $adapter->normalize($ext);
wd_assert(count($norm) === 1 && $norm[0]['wikidata_qid'] === 'Q673659', 'Extracts Q673659 for Marina Beach');
wd_assert($norm[0]['osm_id'] === 'relation/123456', 'Extracts OSM relation ID when available');
wd_assert($adapter->validate($norm)['valid'] === true, 'Valid normalized Marina Beach record passes validation');

// 2. Malformed JSON
$malformedCaught = false;
try {
    WikidataDestinationAdapter::parseSparqlResponse('{bad json');
} catch (RuntimeException $e) {
    $malformedCaught = true;
}
wd_assert($malformedCaught, 'Malformed JSON throws RuntimeException');

// 3. Empty response
$emptyCaught = false;
try {
    WikidataDestinationAdapter::parseSparqlResponse('   ');
} catch (RuntimeException $e) {
    $emptyCaught = true;
}
wd_assert($emptyCaught, 'Empty SPARQL response throws RuntimeException');

$baseValidRow = [
    'destination_id' => 1,
    'destination_name' => 'Marina Beach',
    'wikidata_english_label' => 'Marina Beach',
    'tamil_name' => 'மெரீனா கடற்கரை',
    'hindi_name' => 'मरीना बीच',
    'lat' => 13.0542,
    'lon' => 80.2837,
    'source_url' => 'https://www.wikidata.org/wiki/Q673659',
    'verified_on' => $today,
];

// 4. Invalid coordinates
$badCoord = $baseValidRow;
$badCoord['lat'] = 'not-a-number';
$badCoord['lon'] = 999.0;
wd_assert(WikidataDestinationAdapter::validateRecord($badCoord, $today)['valid'] === false, 'Invalid coordinates rejected');

// 5. Coordinates outside Chennai
$outside = $baseValidRow;
$outside['lat'] = 28.6139;
$outside['lon'] = 77.2090;
wd_assert(WikidataDestinationAdapter::validateRecord($outside, $today)['valid'] === false, 'Coordinates outside Chennai rejected');

// 6. Coordinate drift > 2.5 km -> flagged for manual review
$driftRaw = [
    'destinations' => [
        [
            'id' => 99, 'name' => 'Drift Shrine', 'name_ta' => null, 'name_hi' => null,
            'category' => 'Temple', 'latitude' => 13.0000, 'longitude' => 80.2600, 'aliases' => [],
        ],
    ],
    'bindings' => $bindings,
];
$driftNorm = $adapter->normalize($adapter->extract($driftRaw));
wd_assert(count($driftNorm) === 1 && $driftNorm[0]['coord_flagged'] === 1 && $driftNorm[0]['approval_status'] === 'flagged_manual_review', 'Coordinate drift > 2.5 km flagged for manual review');

// 7. Invalid Tamil text
$badTamil = $baseValidRow;
$badTamil['tamil_name'] = 'Marina Beach Latin';
wd_assert(WikidataDestinationAdapter::validateRecord($badTamil, $today)['valid'] === false, 'Invalid Tamil Unicode rejected');

// 8. Invalid Hindi text
$badHindi = $baseValidRow;
$badHindi['hindi_name'] = 'Marina Beach Latin';
wd_assert(WikidataDestinationAdapter::validateRecord($badHindi, $today)['valid'] === false, 'Invalid Devanagari/Hindi Unicode rejected');

// 9. Invalid URL
$badUrl = $baseValidRow;
$badUrl['source_url'] = 'http://not-wikidata.example/123';
wd_assert(WikidataDestinationAdapter::validateRecord($badUrl, $today)['valid'] === false, 'Invalid Wikidata URL rejected');

// 10. Duplicate destination match (two destinations matching the same QID)
$dupRaw = [
    'destinations' => [
        ['id' => 1, 'name' => 'Marina Beach', 'name_ta' => null, 'name_hi' => null, 'category' => 'Beach', 'latitude' => 13.05418, 'longitude' => 80.28368, 'aliases' => []],
        ['id' => 2, 'name' => 'Marina Promenade', 'name_ta' => null, 'name_hi' => null, 'category' => 'Beach', 'latitude' => 13.05400, 'longitude' => 80.28350, 'aliases' => [['alias' => 'Marina Beach', 'language' => 'en']]],
    ],
    'bindings' => [$bindings[0]],
];
$dupNorm = $adapter->normalize($adapter->extract($dupRaw));
wd_assert(count($dupNorm) === 2 && $dupNorm[0]['match_confidence'] === 'duplicate_qid' && $dupNorm[0]['approval_status'] === 'flagged_manual_review', 'Duplicate destination QID match flagged for manual review');

// 11. Ambiguous destination match (two distinct QIDs with identical score)
$ambigRaw = [
    'destinations' => [
        ['id' => 1, 'name' => 'Marina Beach', 'name_ta' => null, 'name_hi' => null, 'category' => 'Beach', 'latitude' => 13.05418, 'longitude' => 80.28368, 'aliases' => []],
    ],
    'bindings' => [
        $bindings[0],
        [
            'item' => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q673999'],
            'itemLabel' => ['type' => 'literal', 'value' => 'Marina Beach'],
            'taLabel' => ['type' => 'literal', 'value' => 'மெரீனா'],
            'coord' => ['type' => 'literal', 'value' => 'Point(80.2837 13.0542)'],
        ],
    ],
];
$ambigNorm = $adapter->normalize($adapter->extract($ambigRaw));
wd_assert(count($ambigNorm) === 1 && $ambigNorm[0]['match_confidence'] === 'ambiguous' && $ambigNorm[0]['approval_status'] === 'flagged_manual_review', 'Ambiguous destination match flagged for manual review');

// 12 & 13. API timeout / API HTTP error handling via CollectorRunner
class FailingMockWikidataAdapter extends WikidataDestinationAdapter {
    private string $errMsg;
    public function __construct(mysqli $conn, string $errMsg) {
        parent::__construct($conn, 1);
        $this->errMsg = $errMsg;
    }
    public function fetch(): array {
        throw new RuntimeException($this->errMsg);
    }
}

$runner = new CollectorRunner();
$timeoutRes = $runner->run($conn, new FailingMockWikidataAdapter($conn, 'Failed to query Wikidata SPARQL endpoint (timeout)'), null, '/', 'stage');
wd_assert($timeoutRes['status'] === 'error', 'API timeout handled gracefully without crashing');

$httpErrRes = $runner->run($conn, new FailingMockWikidataAdapter($conn, 'Failed to query Wikidata SPARQL endpoint (HTTP 503)'), null, '/', 'stage');
wd_assert($httpErrRes['status'] === 'error', 'API HTTP error handled gracefully without crashing');

// 14. Staging record creation using fixture adapter in --stage mode (live destination_source_checks count preserved)
class FixtureStageWikidataAdapter extends WikidataDestinationAdapter {
    private array $fixtureBindings;
    public function __construct(mysqli $conn, array $fixtureBindings) {
        parent::__construct($conn, 1);
        $this->fixtureBindings = $fixtureBindings;
    }
    public function fetch(): array {
        return [
            'destinations' => [
                [
                    'id' => 1, 'name' => 'Marina Beach', 'name_ta' => 'மெரினா கடற்கரை', 'name_hi' => 'मरीना बीच',
                    'category' => 'Beach', 'latitude' => 13.05418, 'longitude' => 80.28368, 'aliases' => [],
                ],
            ],
            'bindings' => $this->fixtureBindings,
        ];
    }
}

$stageRes = $runner->run($conn, new FixtureStageWikidataAdapter($conn, [$bindings[0]]), null, '/', 'stage');
$stgCount = (int)($conn->query("SELECT COUNT(*) AS c FROM destination_source_checks_staging")->fetch_assoc()['c'] ?? 0);
wd_assert($stageRes['status'] === 'staged' && $stgCount === 1, 'Staging record creation succeeds in --stage mode (1 row in staging)');

// Clean up test run logs from scrape_runs
$conn->query("DELETE FROM scrape_runs WHERE error_message LIKE 'Failed to query Wikidata SPARQL endpoint (%'");

echo "\nSummary: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
