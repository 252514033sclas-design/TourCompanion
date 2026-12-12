<?php
declare(strict_types=1);

/**
 * Clean existing Wikivoyage notes and conservatively enrich short (<35 char)
 * collected destinations using the Wikivoyage CC BY-SA 4.0 MediaWiki API.
 *
 * Strictly stores prose in `destination_notes` — NEVER modifies `destinations.*`.
 *
 * Usage:
 *   php backend/collector/enrich_wikivoyage_notes.php --dry-run
 *   php backend/collector/enrich_wikivoyage_notes.php --apply
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/WikivoyageTourismAdapter.php';

$opts = getopt('', ['dry-run', 'apply']);
$apply = isset($opts['apply']);
$mode = $apply ? 'APPLY' : 'DRY-RUN';
$now = date('Y-m-d H:i:s');

// 1. Clean existing destination_notes rows
$notesRes = $conn->query("SELECT id, destination_name, note_type, note_text FROM destination_notes ORDER BY id ASC");
$cleanedCount = 0;
$beforeArtifacts = 0;
$afterArtifacts = 0;
$artifactRegex = '/(Contents\s+\d+\s+Get\s+in|Climate\s+chart\s*\(|edit\s*\|\s*edit\s+source\]|\[edit\]|<\/?(?:div|span|script|style))/i';

while ($notesRes && $n = $notesRes->fetch_assoc()) {
    $orig = (string)$n['note_text'];
    if (preg_match($artifactRegex, $orig)) {
        $beforeArtifacts++;
    }
    $clean = WikivoyageTourismAdapter::cleanSectionHtml($orig, 700);
    if (preg_match($artifactRegex, $clean)) {
        $afterArtifacts++;
    }
    if ($clean !== $orig && $clean !== '') {
        $cleanedCount++;
        if ($apply) {
            $hash = hash('sha256', json_encode([$n['destination_name'], $n['note_type'], $clean]));
            $up = $conn->prepare("UPDATE destination_notes SET note_text = ?, content_hash = ? WHERE id = ?");
            $id = (int)$n['id'];
            $up->bind_param('ssi', $clean, $hash, $id);
            $up->execute();
            $up->close();
        }
        echo "CLEANED note #{$n['id']} ({$n['destination_name']} / {$n['note_type']}): " . mb_strlen($orig) . " -> " . mb_strlen($clean) . " chars\n";
    }
}

// 2. Load short (<35 char) collected destinations
$dRes = $conn->query(
    "SELECT id, name, overview
     FROM destinations
     WHERE verification_level = 'collected' AND CHAR_LENGTH(TRIM(IFNULL(overview,''))) < 35
     ORDER BY id ASC"
);
$shortDests = [];
while ($dRes && $r = $dRes->fetch_assoc()) {
    $shortDests[] = $r;
}

// Load aliases for those destinations
$aliasMap = [];
if (!empty($shortDests)) {
    $ids = implode(',', array_map(static fn($d) => (int)$d['id'], $shortDests));
    $aRes = $conn->query("SELECT destination_id, alias FROM destination_aliases WHERE destination_id IN ({$ids}) AND language = 'en'");
    while ($aRes && $ar = $aRes->fetch_assoc()) {
        $aliasMap[(int)$ar['destination_id']][] = (string)$ar['alias'];
    }
}

// 3. Batch-query Wikivoyage MediaWiki API (cached under gitignored snapshots dir)
$cacheDir = dirname(__DIR__) . '/scrapers/snapshots/wikivoyage_enrich';
if (!is_dir($cacheDir)) @mkdir($cacheDir, 0775, true);

$pagesByTitle = [];
$chunks = array_chunk($shortDests, 20);
foreach ($chunks as $ci => $chunk) {
    $titles = array_map(static fn($d) => (string)$d['name'], $chunk);
    $cacheFile = "{$cacheDir}/batch_{$ci}.json";
    $rawJson = '';
    if (is_file($cacheFile) && filesize($cacheFile) > 20) {
        $rawJson = (string)file_get_contents($cacheFile);
    } else {
        $url = 'https://en.wikivoyage.org/w/api.php?' . http_build_query([
            'action' => 'query',
            'titles' => implode('|', $titles),
            'prop' => 'extracts|info',
            'inprop' => 'url',
            'exintro' => 1,
            'explaintext' => 1,
            'redirects' => 1,
            'format' => 'json',
        ]);
        $fetched = collector_http_get($url, 15, 2);
        if ($fetched !== null) {
            $rawJson = $fetched;
            @file_put_contents($cacheFile, $fetched);
        }
        if ($ci < count($chunks) - 1) sleep(3); // Polite >= 3s delay
    }
    $decoded = json_decode($rawJson, true);
    foreach ($decoded['query']['pages'] ?? [] as $pg) {
        if (!is_array($pg) || isset($pg['missing'])) continue;
        $t = trim((string)($pg['title'] ?? ''));
        $ext = trim((string)($pg['extract'] ?? ''));
        if ($t !== '' && mb_strlen($ext, 'UTF-8') >= 30) {
            $pagesByTitle[$t] = [
                'title' => $t,
                'extract' => $ext,
                'url' => (string)($pg['fullurl'] ?? 'https://en.wikivoyage.org/wiki/' . rawurlencode(str_replace(' ', '_', $t))),
            ];
        }
    }
}

$pageTitles = array_keys($pagesByTitle);
$enriched = 0; $ambiguous = 0; $noMatch = 0;

echo "\n=== WIKIVOYAGE ENRICHMENT ({$mode}) ===\n";
echo "Available matching Wikivoyage pages: " . count($pageTitles) . "\n";

foreach ($shortDests as $d) {
    $did = (int)$d['id'];
    $name = (string)$d['name'];
    $oldLen = mb_strlen(trim((string)$d['overview']), 'UTF-8');
    $match = WikivoyageTourismAdapter::matchDestinationTitle($name, $aliasMap[$did] ?? [], $pageTitles);

    if ($match === null) {
        $noMatch++;
        continue;
    }
    if ($match['match_type'] === 'ambiguous') {
        $ambiguous++;
        echo "{$did} | {$name} | ambiguous | old_ov={$oldLen} chars\n";
        continue;
    }
    $pg = $pagesByTitle[$match['title']];
    $cleanText = WikivoyageTourismAdapter::cleanSectionHtml($pg['extract'], 600);
    if (mb_strlen($cleanText, 'UTF-8') < 30) {
        $noMatch++;
        continue;
    }

    if ($apply) {
        $srcName = "Wikivoyage ({$pg['title']})";
        $lic = 'CC BY-SA 4.0 License';
        $attr = 'Wikivoyage contributors (CC BY-SA 4.0)';
        $noteType = 'overview_summary';
        $hash = hash('sha256', json_encode([$name, $noteType, $cleanText]));

        $chk = $conn->prepare("SELECT id FROM destination_notes WHERE destination_id = ? AND note_type = ? LIMIT 1");
        $chk->bind_param('is', $did, $noteType);
        $chk->execute();
        $exists = $chk->get_result()->fetch_assoc();
        $chk->close();

        if ($exists) {
            $up = $conn->prepare("UPDATE destination_notes SET note_text = ?, source_name = ?, source_url = ?, licence = ?, attribution = ?, fetched_at = ?, content_hash = ? WHERE id = ?");
            $nid = (int)$exists['id'];
            $up->bind_param('sssssssi', $cleanText, $srcName, $pg['url'], $lic, $attr, $now, $hash, $nid);
            $up->execute();
            $up->close();
        } else {
            $ins = $conn->prepare("INSERT INTO destination_notes (destination_id, destination_name, note_type, note_text, source_name, source_url, licence, attribution, fetched_at, content_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $ins->bind_param('isssssssss', $did, $name, $noteType, $cleanText, $srcName, $pg['url'], $lic, $attr, $now, $hash);
            $ins->execute();
            $ins->close();
        }
    }
    $enriched++;
    echo "{$did} | {$name} | matched ({$match['match_type']}) -> {$pg['title']} | old_ov={$oldLen} | note=" . mb_strlen($cleanText) . " chars\n";
}

echo "\n=== SUMMARY ({$mode}) ===\n";
echo "existing_notes_cleaned={$cleanedCount}\n";
echo "notes_artifacts_before={$beforeArtifacts}\n";
echo "notes_artifacts_after={$afterArtifacts}\n";
echo "short_collected_total=" . count($shortDests) . "\n";
echo "enriched={$enriched}\n";
echo "ambiguous={$ambiguous}\n";
echo "no_wikivoyage_match={$noMatch}\n";
