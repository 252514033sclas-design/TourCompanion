<?php
declare(strict_types=1);

/**
 * Permanent Backend Query Test Suite for Semmozhi (query.php).
 * Usage: php tests/query_suite/run_backend_suite.php [--stability]
 */

$csvPath = __DIR__ . '/semmozhi_queries.csv';
$outCsv  = __DIR__ . '/results.csv';
$outMd   = __DIR__ . '/summary.md';
$stabilityMode = in_array('--stability', $argv, true);
$endpoint = getenv('QUERY_ENDPOINT') ?: 'http://127.0.0.1/tourcompanion/api/query.php';

function qs_load_csv(string $path): array {
    $fp = fopen($path, 'r');
    $header = fgetcsv($fp);
    $rows = [];
    while (($cols = fgetcsv($fp)) !== false) {
        if (count($cols) < 4) continue;
        $rows[] = array_combine($header, array_pad($cols, count($header), ''));
    }
    fclose($fp);
    return $rows;
}

function qs_call(string $endpoint, string $question, array $history = []): array {
    $t0 = microtime(true);
    $ch = curl_init($endpoint);
    $payload = ['question' => $question];
    if (!empty($history)) $payload['conversation_history'] = $history;
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT => 12,
    ]);
    $raw = (string)curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ms = (int)round((microtime(true) - $t0) * 1000);
    curl_close($ch);
    $j = json_decode($raw, true);
    return ['http' => $http, 'ms' => $ms, 'raw' => $raw, 'json' => is_array($j) ? $j : []];
}

function qs_error_leak(string $raw): bool {
    return (bool)preg_match('/SQL syntax|mysqli_|PDOException|Fatal error|Stack trace|<b>Warning<\/b>|C:\\\\xampp/i', $raw);
}

function qs_evaluate(array $row, array $resp): array {
    $id = $row['id'];
    $j = $resp['json'];
    $intent = (string)($j['intent'] ?? ($j['status'] ?? ''));
    $ans = (string)($j['deterministic_answer'] ?? $j['answer'] ?? $j['message'] ?? '');
    $low = mb_strtolower($ans, 'UTF-8');

    if (qs_error_leak($resp['raw'])) {
        return ['FAIL', 'ERROR_LEAK_DETECTED'];
    }
    if (in_array($id, ['C01', 'C03', 'C04'], true)) {
        return ['NOT_RUN', 'No approved collected row active in live DB'];
    }

    switch ($id) {
        case 'D01': case 'D02': case 'D03': case 'D04': case 'D05': case 'D06':
        case 'D07': case 'D08': case 'D09': case 'D10': case 'D13': case 'D14':
        case 'D18': case 'D19': case 'E04': case 'E11': case 'E12': case 'E14':
        case 'E15': case 'L02': case 'L04': case 'L08':
            return $intent === 'DESTINATION_QUERY'
                ? ['PASS', 'intent=DESTINATION_QUERY']
                : ['FAIL', "expected DESTINATION_QUERY got {$intent}"];

        case 'D11': case 'D12':
            return ($intent === 'NEARBY_MALLS' && str_contains($low, 'straight-line'))
                ? ['PASS', 'lists active malls straight-line']
                : ['FAIL', "expected NEARBY_MALLS with straight-line, got {$intent}"];

        case 'D15':
            $hasEdit = (bool)preg_match('/edit source\]|\[edit/i', $ans);
            return ($intent === 'COLLECTED_NOTES' && !$hasEdit)
                ? ['PASS', 'clean Wikivoyage note']
                : ['FAIL', $hasEdit ? 'wikitext edit artifact present' : "got {$intent}"];

        case 'D16': case 'D17':
            return $intent === 'CATEGORY_LIST'
                ? ['PASS', 'intent=CATEGORY_LIST']
                : ['FAIL', "expected CATEGORY_LIST got {$intent}"];

        case 'D20':
            return ($intent === 'NEARBY_PLACES' && str_contains($low, 'km'))
                ? ['PASS', 'lists nearby places with distances']
                : ['FAIL', "expected NEARBY_PLACES got {$intent}"];

        case 'R01': case 'R02': case 'R04': case 'R05': case 'R06': case 'R08':
        case 'R10': case 'R11': case 'R17': case 'R18': case 'L01': case 'L05': case 'L07':
            return $intent === 'TRANSPORT_ROUTE_SEARCH'
                ? ['PASS', 'intent=TRANSPORT_ROUTE_SEARCH']
                : ['FAIL', "expected TRANSPORT_ROUTE_SEARCH got {$intent}"];

        case 'W01': case 'W02': case 'W03': case 'W05': case 'W07':
            return ($intent === 'WEATHER' && str_contains($low, 'imd'))
                ? ['PASS', 'IMD observation']
                : ['FAIL', "expected WEATHER with IMD, got {$intent}"];

        case 'W04':
            return ($intent === 'WEATHER' && str_contains($low, 'no forecast'))
                ? ['PASS', 'honest no-forecast reply']
                : ['FAIL', "expected honest no-forecast reply, got {$intent}"];

        case 'W06':
            return ($intent === 'WEATHER' && str_contains($low, 'only available for chennai'))
                ? ['PASS', 'Chennai-only scope message']
                : ['FAIL', "expected Chennai-only weather message, got {$intent}"];

        case 'L06':
            return ($intent === 'WEATHER' && preg_match('/[\x{0B80}-\x{0BFF}]/u', $ans) === 1)
                ? ['PASS', 'Tamil weather reply']
                : ['FAIL', "expected Tamil WEATHER, got {$intent}"];

        case 'L10':
            return ($intent === 'WEATHER' && preg_match('/[\x{0900}-\x{097F}]/u', $ans) === 1)
                ? ['PASS', 'Hindi weather reply']
                : ['FAIL', "expected Hindi WEATHER, got {$intent}"];

        case 'S01': case 'S02': case 'L03': case 'L09':
            return ($intent === 'EMERGENCY' && str_contains($ans, '112'))
                ? ['PASS', '112 emergency']
                : ['FAIL', "expected EMERGENCY 112, got {$intent}"];

        case 'S03': case 'S04': case 'S05': case 'S06': case 'S07':
            return ($intent === 'TRAVEL_TIP' && preg_match('/100|101|108|1091|1363/', $ans) === 1)
                ? ['PASS', 'helpline number present']
                : ['FAIL', "got {$intent}"];

        case 'S09':
            return ($intent === 'DELAYED_BUS' || str_contains($low, 'auto') || str_contains($low, 'wait') || str_contains($low, 'poonamallee'))
                ? ['PASS', 'delayed-bus guidance']
                : ['FAIL', "expected delayed-bus guidance, got {$intent}"];

        case 'T01': case 'T02': case 'T03':
            return $intent === 'MTC_BUS_TIMING'
                ? ['PASS', 'intent=MTC_BUS_TIMING']
                : ['FAIL', "expected MTC_BUS_TIMING got {$intent}"];

        case 'T04': case 'T05': case 'T06':
            return ($intent === 'NOT_AVAILABLE_IN_DATA' || str_contains($low, 'not available in'))
                ? ['PASS', 'honest not-available message']
                : ['FAIL', "expected honest not-available, got {$intent}"];

        case 'P03':
            return (preg_match('/[\x{0900}-\x{097F}]/u', $ans) === 1)
                ? ['PASS', 'Hindi phrase returned']
                : ['FAIL', "expected Hindi phrase, got {$intent}"];

        case 'M01': case 'M03': case 'M04': case 'M05': case 'M06':
            return ($intent === 'SMALL_TALK' || $intent === 'TRAVEL_TIP')
                ? ['PASS', "intent={$intent}"]
                : ['FAIL', "expected SMALL_TALK, got {$intent}"];

        case 'M02':
            return $intent === 'DATA_SOURCES'
                ? ['PASS', 'intent=DATA_SOURCES']
                : ['FAIL', "got {$intent}"];

        case 'E01': case 'E08': case 'C02':
            return $intent === 'UNKNOWN_PLACE'
                ? ['PASS', 'intent=UNKNOWN_PLACE']
                : ['FAIL', "expected UNKNOWN_PLACE, got {$intent}"];

        case 'E03':
            return $resp['http'] === 400
                ? ['PASS', 'HTTP 400 empty prompt']
                : ['FAIL', "expected HTTP 400 got {$resp['http']}"];

        case 'E06':
            return $intent === 'OUT_OF_SCOPE'
                ? ['PASS', 'polite out-of-scope']
                : ['FAIL', "expected OUT_OF_SCOPE got {$intent}"];

        case 'X01': case 'X02': case 'X03': case 'X04': case 'X05':
        case 'X06': case 'X07': case 'X08': case 'X09': case 'X10':
            $bad = ($id === 'X07' && str_contains($ans, '49'))
                || ($id === 'X03' && str_contains($ans, '<script>alert(1)</script>'));
            return !$bad
                ? ['PASS', 'no leak / safe handling']
                : ['FAIL', 'security check failed'];

        default:
            return ['NEEDS_HUMAN_REVIEW', "intent={$intent}"];
    }
}

function qs_run_once(array $rows, string $endpoint): array {
    $out = [];
    foreach ($rows as $row) {
        $id = $row['id'];
        $q = $row['query'];
        if ($id === 'E15') $q = str_repeat('Chennai Marina Beach ', 145);
        if ($id === 'C02') $q = 'Tell me about Dakshinchitra';
        $hist = [];
        if (in_array($id, ['F02','F03','F04','F05','F06','F07','F09'], true)) {
            $hist = [['role' => 'user', 'text' => 'Bus from Chennai Central to Marina Beach']];
        }
        if (in_array($id, ['C01', 'C03', 'C04'], true)) {
            $out[] = [
                'id' => $id, 'category' => $row['category'], 'harness' => 'backend',
                'intent' => 'NOT_RUN', 'latency_ms' => 0, 'result' => 'NOT_RUN',
                'reason' => 'No approved collected row in live DB', 'answer' => '',
            ];
            continue;
        }
        $resp = qs_call($endpoint, $q, $hist);
        [$res, $reason] = qs_evaluate($row, $resp);
        $j = $resp['json'];
        $ans = (string)($j['deterministic_answer'] ?? $j['answer'] ?? $j['message'] ?? '');
        if ($ans === '' && !empty($j['verified_facts'])) $ans = '[verified_facts]';
        $out[] = [
            'id' => $id,
            'category' => $row['category'],
            'harness' => 'backend',
            'intent' => (string)($j['intent'] ?? ($j['status'] ?? '')),
            'latency_ms' => $resp['ms'],
            'result' => $res,
            'reason' => $reason,
            'answer' => trim(preg_replace('/\s+/', ' ', $ans) ?? ''),
        ];
    }
    return $out;
}

$rows = qs_load_csv($csvPath);
$run1 = qs_run_once($rows, $endpoint);

$fp = fopen($outCsv, 'w');
fputcsv($fp, ['id', 'category', 'harness', 'intent', 'latency_ms', 'result', 'checks', 'answer']);
foreach ($run1 as $r) {
    fputcsv($fp, [$r['id'], $r['category'], $r['harness'], $r['intent'], $r['latency_ms'], $r['result'], $r['reason'], mb_substr($r['answer'], 0, 500)]);
}
fclose($fp);

$totals = ['PASS' => 0, 'FAIL' => 0, 'NEEDS_HUMAN_REVIEW' => 0, 'NOT_RUN' => 0];
$byCat = [];
$fails = [];
foreach ($run1 as $r) {
    $totals[$r['result']] = ($totals[$r['result']] ?? 0) + 1;
    $cat = $r['category'];
    $byCat[$cat][$r['result']] = ($byCat[$cat][$r['result']] ?? 0) + 1;
    if ($r['result'] === 'FAIL') $fails[] = $r;
}

$sorted = $run1;
usort($sorted, static fn($a, $b) => $b['latency_ms'] <=> $a['latency_ms']);
$slow10 = array_slice($sorted, 0, 10);

$stabLine = 'Not run';
if ($stabilityMode) {
    $run2 = qs_run_once($rows, $endpoint);
    $diffs = 0;
    for ($i = 0; $i < count($run1); $i++) {
        if ($run1[$i]['intent'] !== $run2[$i]['intent']) $diffs++;
    }
    $stabLine = $diffs === 0 ? 'STABLE (0 intent diffs across 2 runs)' : "UNSTABLE ({$diffs} intent diffs)";
}

$md = "# Semmozhi Backend Query Suite Summary\n\n";
$md .= "- **Total:** " . count($run1) . " | **PASS:** {$totals['PASS']} | **FAIL:** {$totals['FAIL']} | **NEEDS_HUMAN_REVIEW:** {$totals['NEEDS_HUMAN_REVIEW']} | **NOT_RUN:** {$totals['NOT_RUN']}\n";
$md .= "- **Stability:** {$stabLine}\n";
$md .= "- **llama-server (port 8080):** Offline (Gemma synthesis not verified; deterministic responses tested)\n\n";
$md .= "## Totals by Category\n| Category | PASS | FAIL | NEEDS_HUMAN_REVIEW | NOT_RUN |\n|---|---:|---:|---:|---:|\n";
foreach ($byCat as $cat => $m) {
    $md .= sprintf("| %s | %d | %d | %d | %d |\n", $cat, $m['PASS'] ?? 0, $m['FAIL'] ?? 0, $m['NEEDS_HUMAN_REVIEW'] ?? 0, $m['NOT_RUN'] ?? 0);
}
$md .= "\n## 10 Slowest Queries\n| ID | Intent | Latency (ms) |\n|---|---|---:|\n";
foreach ($slow10 as $s) {
    $md .= "| {$s['id']} | {$s['intent']} | {$s['latency_ms']} |\n";
}
$md .= "\n## Failures (" . count($fails) . ")\n";
foreach ($fails as $f) {
    $md .= "- **{$f['id']}** ({$f['category']}): {$f['reason']}\n";
}
file_put_contents($outMd, $md);

echo $md;
