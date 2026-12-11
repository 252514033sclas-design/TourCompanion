<?php
/**
 * Unified CLI runner for TourCompanion Phase A-D data collection adapters.
 * Usage: php backend/collector/run_collector.php --source=all|imd|wikidata|wikivoyage|mtc [--limit=56]
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/CollectorRunner.php';
require_once __DIR__ . '/ImdChennaiAdapter.php';
require_once __DIR__ . '/WikidataDestinationAdapter.php';
require_once __DIR__ . '/WikivoyageTourismAdapter.php';
require_once __DIR__ . '/MtcVerificationAdapter.php';

$opts = getopt('', ['source::', 'limit::', 'dry-run', 'stage']);
$source = strtolower((string)($opts['source'] ?? 'all'));
$limit = isset($opts['limit']) ? max(1, (int)$opts['limit']) : 56;
$mode = isset($opts['dry-run']) ? 'dry-run' : (isset($opts['stage']) ? 'stage' : 'publish');

// Record TN Tourism policy check in `sources` (marked disallowed/skipped per copyright check)
collector_upsert_source($conn, [
    'source_id' => 'tn_tourism_chennai',
    'name' => 'Tamil Nadu Tourism (Chennai)',
    'owner' => 'Department of Tourism, Government of Tamil Nadu',
    'url' => 'https://www.tamilnadutourism.tn.gov.in/destinations/chennai',
    'licence_name' => 'All Rights Reserved',
    'licence_url' => 'https://www.tamilnadutourism.tn.gov.in/copyright',
    'attribution_text' => 'All rights reserved © Tamil Nadu Tourism 2026',
    'robots_result' => 'HTTP 200 (User-agent: * Disallow: empty)',
    'terms_checked_on' => date('Y-m-d'),
    'terms_notes' => 'Copyright page & footer state "All rights reserved © Tamil Nadu Tourism 2026" with no open reuse licence; skipped bulk-copying and routed Phase C to Wikivoyage (CC BY-SA 4.0).',
    'is_allowed' => 0,
], null);

$adapters = [];
if ($source === 'all' || $source === 'imd') {
    $adapters[] = new ImdChennaiAdapter();
}
if ($source === 'all' || $source === 'wikidata') {
    $adapters[] = new WikidataDestinationAdapter($conn, $limit);
}
if ($source === 'all' || $source === 'wikivoyage') {
    $adapters[] = new WikivoyageTourismAdapter();
}
if ($source === 'all' || $source === 'mtc') {
    $adapters[] = new MtcVerificationAdapter($conn, min($limit, 25));
}

if (empty($adapters)) {
    fwrite(STDERR, "Unknown source '{$source}'. Use all|imd|wikidata|wikivoyage|mtc.\n");
    exit(1);
}

$runner = new CollectorRunner();
$anyError = false;
foreach ($adapters as $adapter) {
    $res = $runner->run($conn, $adapter, null, '/', $mode);
    if ($res['status'] === 'error') {
        $anyError = true;
    }
}

exit($anyError ? 1 : 0);
