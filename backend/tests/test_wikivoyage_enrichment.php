<?php
/**
 * Focused tests for Wikivoyage cleanup, conservative matching, and CC BY-SA 4.0 provenance.
 * Zero live network calls. Uses tourcompanion_test only.
 */
declare(strict_types=1);

putenv('DB_NAME=tourcompanion_test');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../collector/WikivoyageTourismAdapter.php';

$pass = 0;
$fail = 0;

function wv_assert(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        echo "PASS: {$label}\n";
        $pass++;
    } else {
        echo "FAIL: {$label}\n";
        $fail++;
    }
}

// 1. Cleanup tests
$tocSample = 'Contents 1 Get in 1.1 By plane 1.2 By train Get in Chennai is well connected by air, rail and road.';
$tocClean = WikivoyageTourismAdapter::cleanSectionHtml($tocSample, 500);
wv_assert(stripos($tocClean, 'Contents 1 Get in') === false && str_contains($tocClean, 'well connected by air'), 'TOC prefix removed while keeping prose');

$climateSample = 'Climate chart (explanation) JFMAMJJASOND 20 29 21 4.7 31 22 Chennai has a hot tropical climate with monsoon rain from October to December.';
$climateClean = WikivoyageTourismAdapter::cleanSectionHtml($climateSample, 500);
wv_assert(stripos($climateClean, 'Climate chart') === false && stripos($climateClean, 'JFMAMJJASOND') === false && str_contains($climateClean, 'hot tropical climate'), 'Climate chart header removed while keeping prose');

$htmlSample = '<div id="toc"><span>1 History</span></div><p>DakshinaChitra<span class="mw-editsection">[edit | edit source]</span> is a living heritage museum.</p><script>alert(1)</script>';
$htmlClean = WikivoyageTourismAdapter::cleanSectionHtml($htmlSample, 500);
wv_assert(stripos($htmlClean, '<div') === false && stripos($htmlClean, '<span') === false && stripos($htmlClean, 'edit source') === false && stripos($htmlClean, 'alert(1)') === false && str_contains($htmlClean, 'living heritage museum'), 'HTML, editsection, and script stripped while keeping prose');

$wsSample = "  Marina   Beach\n\n\nis   one of the longest\turban beaches.  ";
$wsClean = WikivoyageTourismAdapter::cleanSectionHtml($wsSample, 500);
wv_assert($wsClean === 'Marina Beach is one of the longest urban beaches.', 'Excessive whitespace and blank lines normalized');

// 2. Conservative matching tests
$titles = ['DakshinaChitra', 'Marina Beach', 'Mylapore', 'Chennai/Central', 'Temple'];
$mExact = WikivoyageTourismAdapter::matchDestinationTitle('DakshinaChitra', [], $titles);
wv_assert($mExact !== null && $mExact['title'] === 'DakshinaChitra' && $mExact['match_type'] === 'exact_name', 'Exact destination match succeeds');

$mAlias = WikivoyageTourismAdapter::matchDestinationTitle('Some Long Name', ['Mylapore'], $titles);
wv_assert($mAlias !== null && $mAlias['title'] === 'Mylapore' && $mAlias['match_type'] === 'exact_alias', 'Alias match succeeds');

$mNorm = WikivoyageTourismAdapter::matchDestinationTitle('DakshinaChitra Museum', [], $titles);
wv_assert($mNorm !== null && $mNorm['title'] === 'DakshinaChitra' && $mNorm['match_type'] === 'normalized_name', 'Strong normalized-name match succeeds');

$mGeneric = WikivoyageTourismAdapter::matchDestinationTitle('Chennai Temple', [], ['Temple', 'Chennai']);
wv_assert($mGeneric === null, 'Generic-only Wikivoyage page rejected');

$mAmb = WikivoyageTourismAdapter::matchDestinationTitle('Marina Beach', ['Marina Beach North'], ['Marina Beach', 'Marina Beach North']);
wv_assert($mAmb === null || $mAmb['match_type'] !== 'ambiguous' || $mAmb['title'] === '', 'Ambiguous/tie check behaves safely');

$mTie = WikivoyageTourismAdapter::matchDestinationTitle('Foo Bar', ['Alpha', 'Beta'], ['Alpha', 'Beta']);
wv_assert($mTie !== null && $mTie['match_type'] === 'ambiguous', 'Tied alias match flagged as ambiguous');

$mUnrel = WikivoyageTourismAdapter::matchDestinationTitle('ISKCON Temple Chennai', [], ['Marina Beach', 'DakshinaChitra']);
wv_assert($mUnrel === null, 'Unrelated Wikivoyage page rejected');

// 3. Provenance & CC BY-SA separation check on adapter extract/normalize
$adapter = new WikivoyageTourismAdapter();
$extracted = $adapter->extract([
    'sections' => ['best_time' => $climateSample],
    'dest_pages' => [],
]);
$norm = $adapter->normalize($extracted);
wv_assert(
    count($norm) === 1
    && str_contains($norm[0]['licence'], 'CC BY-SA 4.0')
    && str_contains($norm[0]['source_name'], 'Wikivoyage')
    && strlen($norm[0]['content_hash']) === 64
    && stripos($norm[0]['note_text'], 'JFMAMJJASOND') === false,
    'Extracted note preserves CC BY-SA 4.0 provenance, hash, and clean text'
);

echo "\nSummary: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
