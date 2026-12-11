<?php
declare(strict_types=1);

require_once __DIR__ . '/CollectorInterface.php';
require_once __DIR__ . '/CollectorRunner.php';

class WikidataDestinationAdapter implements SourceAdapterInterface {
    private const SPARQL_URL = 'https://query.wikidata.org/sparql';

    private mysqli $conn;
    private int $maxDestinations;
    public array $lastStats = [
        'retrieved' => 0,
        'matched' => 0,
        'rejected' => 0,
        'flagged' => 0,
        'staged' => 0,
    ];
    public array $lastRejectedDetails = [];

    public function __construct(mysqli $conn, int $maxDestinations = 56) {
        $this->conn = $conn;
        $this->maxDestinations = $maxDestinations;
    }

    public function getSourceId(): string {
        return 'wikidata_destinations';
    }

    public function getSourceMeta(): array {
        return [
            'source_id' => 'wikidata_destinations',
            'name' => 'Wikidata',
            'owner' => 'Wikimedia Foundation / Wikidata Contributors',
            'url' => 'https://query.wikidata.org/',
            'licence_name' => 'CC0 1.0',
            'licence_status' => 'cc0_public_domain',
            'licence_url' => 'https://creativecommons.org/publicdomain/zero/1.0/',
            'attribution_text' => 'Wikidata (CC0)',
            'robots_result' => 'HTTP 200 (SPARQL endpoint permitted for bounded queries with User-Agent)',
            'terms_checked_on' => date('Y-m-d'),
            'terms_notes' => 'Chosen over Overpass (ODbL) to avoid ODbL share-alike contamination; structured claims are CC0 1.0. Uses 1 bounded 25km Chennai SPARQL query matched to our 56 destinations.',
            'is_allowed' => 1,
        ];
    }

    public static function normalizeLabel(string $s): string {
        $clean = preg_replace('/\([^)]*\)/', ' ', mb_strtolower($s, 'UTF-8'));
        $clean = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', (string)$clean);
        return trim((string)preg_replace('/\s+/', ' ', (string)$clean));
    }

    public static function cleanNameTokens(string $name): array {
        $norm = self::normalizeLabel($name);
        $stop = ['the', 'and', 'of', 'in', 'at', 'chennai', 'park', 'museum', 'temple', 'beach', 'church', 'mall'];
        $words = array_values(array_filter(explode(' ', $norm), fn($w) => mb_strlen($w, 'UTF-8') >= 3 && !in_array($w, $stop, true)));
        if (empty($words)) {
            $words = array_values(array_filter(explode(' ', $norm), fn($w) => mb_strlen($w, 'UTF-8') >= 3));
        }
        return $words;
    }

    public static function haversineMeters(float $lat1, float $lon1, float $lat2, float $lon2): int {
        $r = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
        return (int)round(2 * $r * asin(min(1.0, sqrt($a))));
    }

    public static function isValidCoordinates($lat, $lon): bool {
        if ($lat === null || $lon === null) {
            return true;
        }
        if (!is_numeric($lat) || !is_numeric($lon)) {
            return false;
        }
        $fLat = (float)$lat;
        $fLon = (float)$lon;
        return is_finite($fLat) && is_finite($fLon) && $fLat >= -90.0 && $fLat <= 90.0 && $fLon >= -180.0 && $fLon <= 180.0;
    }

    public static function isInsideChennaiBounds(?float $lat, ?float $lon): bool {
        if ($lat === null || $lon === null) {
            return true;
        }
        return $lat >= 12.70 && $lat <= 13.35 && $lon >= 79.90 && $lon <= 80.40;
    }

    public static function isValidWikidataUrl(?string $url): bool {
        if ($url === null || trim($url) === '') {
            return false;
        }
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        return (bool)preg_match('#^https://www\.wikidata\.org/wiki/Q\d+$#i', trim($url));
    }

    public static function isValidDateStr(?string $dateStr, ?string $refDate = null): bool {
        if ($dateStr === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
            return false;
        }
        $ts = strtotime($dateStr);
        $refTs = strtotime($refDate ?? date('Y-m-d'));
        if ($ts === false || $refTs === false) {
            return false;
        }
        return ($ts >= $refTs - 14 * 86400) && ($ts <= $refTs + 2 * 86400);
    }

    public static function parseSparqlResponse(string $json): array {
        if (trim($json) === '') {
            throw new RuntimeException('Empty response from Wikidata SPARQL API');
        }
        $decoded = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new RuntimeException('Malformed JSON from Wikidata SPARQL API: ' . json_last_error_msg());
        }
        if (!isset($decoded['results']['bindings']) || !is_array($decoded['results']['bindings'])) {
            throw new RuntimeException('Missing results.bindings in Wikidata SPARQL JSON');
        }
        return $decoded['results']['bindings'];
    }

    private function loadDestinationsAndAliases(): array {
        $dests = [];
        $sql = "SELECT id, name, name_ta, name_hi, category, latitude, longitude, source_url
                FROM destinations WHERE is_active = 1 ORDER BY id ASC LIMIT ?";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param('i', $this->maxDestinations);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $row['aliases'] = [];
            $dests[(int)$row['id']] = $row;
        }
        $stmt->close();

        try {
            $aRes = $this->conn->query("SELECT destination_id, alias, language FROM destination_aliases");
            if ($aRes) {
                while ($ar = $aRes->fetch_assoc()) {
                    $did = (int)$ar['destination_id'];
                    if (isset($dests[$did])) {
                        $dests[$did]['aliases'][] = [
                            'alias' => (string)$ar['alias'],
                            'language' => (string)$ar['language'],
                        ];
                    }
                }
            }
        } catch (Throwable $e) {
            // Optional alias enrichment
        }

        return array_values($dests);
    }

    public function fetch(): array {
        $dests = $this->loadDestinationsAndAliases();

        $sparql = 'SELECT ?item ?itemLabel ?taLabel ?hiLabel ?coord ?osmRel ?osmNode WHERE {
  SERVICE wikibase:around {
    ?item wdt:P625 ?coord .
    bd:serviceParam wikibase:center "Point(80.2707 13.0827)"^^geo:wktLiteral .
    bd:serviceParam wikibase:radius "25" .
  }
  OPTIONAL { ?item rdfs:label ?taLabel . FILTER(LANG(?taLabel) = "ta") }
  OPTIONAL { ?item rdfs:label ?hiLabel . FILTER(LANG(?hiLabel) = "hi") }
  FILTER(BOUND(?taLabel) || BOUND(?hiLabel))
  OPTIONAL { ?item wdt:P402 ?osmRel . }
  OPTIONAL { ?item wdt:P11693 ?osmNode . }
  SERVICE wikibase:label { bd:serviceParam wikibase:language "en". }
} LIMIT 600';

        $url = self::SPARQL_URL . '?format=json&query=' . urlencode($sparql);
        $json = collector_http_get($url, 25, 3, ['Accept: application/sparql-results+json']);
        if ($json === null) {
            throw new RuntimeException('Failed to query Wikidata SPARQL endpoint (HTTP error or timeout)');
        }
        collector_save_snapshot('wikidata_sparql', 'json', $json);

        $bindings = self::parseSparqlResponse($json);
        $this->lastStats['retrieved'] = count($bindings);

        return [
            'destinations' => $dests,
            'bindings' => $bindings,
        ];
    }

    public function extract(array $raw): array {
        $dests = $raw['destinations'] ?? [];
        $bindings = $raw['bindings'] ?? [];
        $this->lastStats['retrieved'] = count($bindings);
        $fetchedAt = date('Y-m-d H:i:s');

        $candidates = [];
        foreach ($bindings as $b) {
            $itemUri = (string)($b['item']['value'] ?? '');
            if (!preg_match('/(Q\d+)$/', $itemUri, $qm)) {
                continue;
            }
            $qid = $qm[1];
            $en = trim((string)($b['itemLabel']['value'] ?? ''));
            $ta = $b['taLabel']['value'] ?? null;
            $hi = $b['hiLabel']['value'] ?? null;
            $wkt = (string)($b['coord']['value'] ?? '');
            $lat = null;
            $lon = null;
            if (preg_match('/Point\(([-\d\.]+)\s+([-\d\.]+)\)/i', $wkt, $cm)) {
                $lon = (float)$cm[1];
                $lat = (float)$cm[2];
            }
            $osmId = null;
            if (!empty($b['osmRel']['value'])) {
                $osmId = 'relation/' . $b['osmRel']['value'];
            } elseif (!empty($b['osmNode']['value'])) {
                $osmId = 'node/' . $b['osmNode']['value'];
            }
            $candidates[] = [
                'qid' => $qid,
                'en' => $en,
                'en_norm' => self::normalizeLabel($en),
                'ta' => $ta,
                'hi' => $hi,
                'lat' => $lat,
                'lon' => $lon,
                'osm_id' => $osmId,
            ];
        }

        $out = [];
        $qidOwners = [];

        foreach ($dests as $d) {
            $did = (int)$d['id'];
            $dName = (string)$d['name'];
            $dNorm = self::normalizeLabel($dName);
            $dLat = $d['latitude'] !== null ? (float)$d['latitude'] : null;
            $dLon = $d['longitude'] !== null ? (float)$d['longitude'] : null;
            $tokens = self::cleanNameTokens($dName);
            $aliases = $d['aliases'] ?? [];

            $scored = [];
            foreach ($candidates as $cand) {
                $score = 0;
                if ($cand['en_norm'] !== '' && $cand['en_norm'] === $dNorm) {
                    $score += 300;
                }
                foreach ($aliases as $al) {
                    $alVal = trim((string)$al['alias']);
                    if ($alVal === '') continue;
                    $alNorm = self::normalizeLabel($alVal);
                    if ($alNorm !== '' && $cand['en_norm'] === $alNorm) {
                        $score += 240;
                    }
                    if ($al['language'] === 'ta' && $cand['ta'] && mb_strpos((string)$cand['ta'], $alVal, 0, 'UTF-8') !== false) {
                        $score += 180;
                    }
                    if ($al['language'] === 'hi' && $cand['hi'] && mb_strpos((string)$cand['hi'], $alVal, 0, 'UTF-8') !== false) {
                        $score += 180;
                    }
                }
                $tokenHits = 0;
                foreach ($tokens as $tok) {
                    if ($cand['en_norm'] !== '' && mb_strpos($cand['en_norm'], $tok, 0, 'UTF-8') !== false) {
                        $tokenHits++;
                    }
                }
                $score += ($tokenHits * 100);
                if ($score <= 0) {
                    continue;
                }

                $dist = ($dLat !== null && $dLon !== null && $cand['lat'] !== null && $cand['lon'] !== null)
                    ? self::haversineMeters($dLat, $dLon, $cand['lat'], $cand['lon'])
                    : null;
                if ($dist !== null) {
                    if ($dist <= 500) $score += 150;
                    elseif ($dist <= 1500) $score += 100;
                    elseif ($dist <= 2500) $score += 40;
                    elseif ($dist > 5000) $score -= 120;
                }
                if ($score > 0) {
                    $scored[] = ['cand' => $cand, 'score' => $score, 'dist' => $dist];
                }
            }

            if (empty($scored)) {
                continue;
            }
            usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
            $top = $scored[0];
            $second = $scored[1] ?? null;

            $confidence = 'high';
            if ($second !== null && ($top['score'] - $second['score']) <= 30 && $second['cand']['qid'] !== $top['cand']['qid']) {
                $confidence = 'ambiguous';
            } elseif ($top['score'] < 180) {
                $confidence = 'medium';
            }

            $qid = $top['cand']['qid'];
            $qidOwners[$qid][] = $did;

            $out[] = [
                'destination_id' => $did,
                'destination_name' => $dName,
                'stored_name_ta' => $d['name_ta'] ?? null,
                'stored_name_hi' => $d['name_hi'] ?? null,
                'stored_lat' => $dLat,
                'stored_lon' => $dLon,
                'wikidata_english_label' => $top['cand']['en'],
                'tamil_name' => $top['cand']['ta'],
                'hindi_name' => $top['cand']['hi'],
                'lat' => $top['cand']['lat'],
                'lon' => $top['cand']['lon'],
                'category' => (string)$d['category'],
                'osm_id' => $top['cand']['osm_id'],
                'wikidata_qid' => $qid,
                'match_confidence' => $confidence,
                'source_url' => 'https://www.wikidata.org/wiki/' . $qid,
                'fetched_at' => $fetchedAt,
            ];
        }

        // Mark duplicate QID matches across different destinations for manual review
        foreach ($out as &$item) {
            if (count($qidOwners[$item['wikidata_qid']] ?? []) > 1) {
                $item['match_confidence'] = 'duplicate_qid';
            }
        }

        $this->lastStats['matched'] = count($out);
        return $out;
    }

    public function normalize(array $extracted): array {
        $norm = [];
        $today = date('Y-m-d');
        foreach ($extracted as $item) {
            $enLabel = trim(strip_tags((string)($item['wikidata_english_label'] ?? '')));
            $ta = $item['tamil_name'] !== null ? trim(strip_tags((string)$item['tamil_name'])) : null;
            $hi = $item['hindi_name'] !== null ? trim(strip_tags((string)$item['hindi_name'])) : null;
            if ($ta === '') $ta = null;
            if ($hi === '') $hi = null;

            $lat = $item['lat'];
            $lon = $item['lon'];
            $dist = null;
            $flagged = 0;
            $flagReasons = [];

            if ($lat !== null && $lon !== null && is_numeric($lat) && is_numeric($lon) && $item['stored_lat'] !== null && $item['stored_lon'] !== null) {
                $dist = self::haversineMeters((float)$item['stored_lat'], (float)$item['stored_lon'], (float)$lat, (float)$lon);
                if ($dist > 2500) {
                    $flagged = 1;
                    $flagReasons[] = "coord_drift_{$dist}m";
                }
            }

            $conf = (string)($item['match_confidence'] ?? 'high');
            if ($conf === 'ambiguous' || $conf === 'duplicate_qid') {
                $flagged = 1;
                $flagReasons[] = $conf;
            }

            $diffParts = [];
            if ($enLabel !== '') $diffParts[] = "en={$enLabel}";
            if ($ta !== null) {
                $taChanged = ($ta !== ($item['stored_name_ta'] ?? ''));
                $diffParts[] = $taChanged ? "ta_diff={$ta}" : "ta_match={$ta}";
            }
            if ($hi !== null) {
                $hiChanged = ($hi !== ($item['stored_name_hi'] ?? ''));
                $diffParts[] = $hiChanged ? "hi_diff={$hi}" : "hi_match={$hi}";
            }
            if ($dist !== null) $diffParts[] = "delta={$dist}m";
            if ($flagged) $diffParts[] = "FLAGGED(" . implode(',', $flagReasons) . ")";

            $diffSummary = mb_substr(implode('; ', $diffParts) ?: 'matched_qid', 0, 500, 'UTF-8');
            $approvalStatus = $flagged ? 'flagged_manual_review' : 'pending_review';
            $hashPayload = json_encode([$item['destination_id'], $enLabel, $ta, $hi, $lat, $lon, $item['wikidata_qid'], $item['osm_id']]);

            $norm[] = [
                'destination_id' => (int)$item['destination_id'],
                'destination_name' => mb_substr(trim((string)$item['destination_name']), 0, 160, 'UTF-8'),
                'wikidata_english_label' => mb_substr($enLabel, 0, 200, 'UTF-8'),
                'tamil_name' => $ta !== null ? mb_substr($ta, 0, 200, 'UTF-8') : null,
                'hindi_name' => $hi !== null ? mb_substr($hi, 0, 200, 'UTF-8') : null,
                'lat' => $lat !== null && is_numeric($lat) ? (float)$lat : null,
                'lon' => $lon !== null && is_numeric($lon) ? (float)$lon : null,
                'stored_lat' => $item['stored_lat'],
                'stored_lon' => $item['stored_lon'],
                'distance_m' => $dist,
                'category' => mb_substr(trim((string)($item['category'] ?? '')), 0, 120, 'UTF-8'),
                'osm_id' => !empty($item['osm_id']) ? mb_substr((string)$item['osm_id'], 0, 64, 'UTF-8') : null,
                'wikidata_qid' => mb_substr((string)($item['wikidata_qid'] ?? ''), 0, 32, 'UTF-8'),
                'coord_flagged' => $flagged,
                'diff_summary' => $diffSummary,
                'validation_result' => $flagged ? ('FLAGGED: ' . implode(', ', $flagReasons)) : 'VALID',
                'source_url' => mb_substr(trim((string)($item['source_url'] ?? '')), 0, 255, 'UTF-8'),
                'licence' => 'CC0 1.0',
                'attribution' => 'Wikidata (CC0)',
                'fetched_at' => $item['fetched_at'] ?? date('Y-m-d H:i:s'),
                'verified_on' => $item['verified_on'] ?? $today,
                'approval_status' => $approvalStatus,
                'match_confidence' => $conf,
                'content_hash' => hash('sha256', (string)$hashPayload),
            ];
        }
        return $norm;
    }

    public static function validateRecord(array $row, ?string $refDate = null): array {
        $errors = [];
        $destName = trim((string)($row['destination_name'] ?? ''));
        $enLabel = trim((string)($row['wikidata_english_label'] ?? $destName));

        if ($destName === '' || $enLabel === '' || preg_match('/^Q\d+$/', $enLabel)) {
            $errors[] = 'Empty or unresolved English label';
        }
        if (($row['tamil_name'] ?? null) !== null && trim((string)$row['tamil_name']) !== '') {
            if (!preg_match('/\p{Tamil}/u', (string)$row['tamil_name'])) {
                $errors[] = 'Invalid Tamil Unicode text';
            }
        }
        if (($row['hindi_name'] ?? null) !== null && trim((string)$row['hindi_name']) !== '') {
            if (!preg_match('/\p{Devanagari}/u', (string)$row['hindi_name'])) {
                $errors[] = 'Invalid Devanagari/Hindi Unicode text';
            }
        }
        if (!self::isValidCoordinates($row['lat'] ?? null, $row['lon'] ?? null)) {
            $errors[] = 'Invalid coordinates';
        } elseif (!self::isInsideChennaiBounds(
            isset($row['lat']) ? (float)$row['lat'] : null,
            isset($row['lon']) ? (float)$row['lon'] : null
        )) {
            $errors[] = 'Coordinates outside Chennai bounds';
        }
        if (!self::isValidUrlOrWikidata($row['source_url'] ?? null)) {
            $errors[] = 'Invalid Wikidata URL';
        }
        if (!self::isValidDateStr($row['verified_on'] ?? null, $refDate)) {
            $errors[] = 'Invalid verified_on date';
        }

        return ['valid' => count($errors) === 0, 'errors' => $errors];
    }

    private static function isValidUrlOrWikidata(?string $url): bool {
        return self::isValidWikidataUrl($url);
    }

    /**
     * Partition normalized rows into valid (accepted for staging) and rejected malformed rows.
     */
    public function partitionRecords(array $normalized, ?string $refDate = null): array {
        $accepted = [];
        $rejected = [];
        $flaggedCount = 0;

        foreach ($normalized as $row) {
            $chk = self::validateRecord($row, $refDate);
            if ($chk['valid']) {
                $accepted[] = $row;
                if (!empty($row['coord_flagged'])) {
                    $flaggedCount++;
                }
            } else {
                $rejected[] = [
                    'destination_id' => $row['destination_id'] ?? 0,
                    'destination_name' => $row['destination_name'] ?? '',
                    'errors' => $chk['errors'],
                ];
            }
        }

        $this->lastStats['rejected'] = count($rejected);
        $this->lastStats['flagged'] = $flaggedCount;
        $this->lastRejectedDetails = $rejected;

        return ['accepted' => $accepted, 'rejected' => $rejected];
    }

    public function validate(array $normalized): array {
        if (count($normalized) === 0) {
            return ['valid' => false, 'errors' => ['No destination records matched from Wikidata']];
        }
        $errors = [];
        foreach ($normalized as $row) {
            $chk = self::validateRecord($row);
            if (!$chk['valid']) {
                $name = $row['destination_name'] ?: ('#' . ($row['destination_id'] ?? '?'));
                $errors[] = "{$name}: " . implode(', ', $chk['errors']);
            }
        }
        return ['valid' => count($errors) === 0, 'errors' => $errors];
    }

    public function toStaging(mysqli $conn, array $normalized): array {
        $part = $this->partitionRecords($normalized);
        $accepted = $part['accepted'];

        $conn->query("TRUNCATE TABLE destination_source_checks_staging");
        $stmt = $conn->prepare(
            "INSERT INTO destination_source_checks_staging
             (destination_id, destination_name, wikidata_english_label, tamil_name, hindi_name, lat, lon, stored_lat, stored_lon, distance_m, category, osm_id, wikidata_qid, coord_flagged, diff_summary, validation_result, source_url, licence, attribution, fetched_at, verified_on, approval_status, match_confidence, content_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($accepted as $r) {
            $stmt->bind_param(
                'issssddddisssissssssssss',
                $r['destination_id'], $r['destination_name'], $r['wikidata_english_label'],
                $r['tamil_name'], $r['hindi_name'],
                $r['lat'], $r['lon'], $r['stored_lat'], $r['stored_lon'],
                $r['distance_m'], $r['category'], $r['osm_id'], $r['wikidata_qid'],
                $r['coord_flagged'], $r['diff_summary'], $r['validation_result'],
                $r['source_url'], $r['licence'], $r['attribution'],
                $r['fetched_at'], $r['verified_on'], $r['approval_status'],
                $r['match_confidence'], $r['content_hash']
            );
            $stmt->execute();
        }
        $stmt->close();

        $this->lastStats['staged'] = count($accepted);

        $changed = 0;
        $res = $conn->query(
            "SELECT COUNT(*) AS c FROM destination_source_checks_staging s
             LEFT JOIN destination_source_checks l ON s.destination_id = l.destination_id
             WHERE l.content_hash IS NULL OR l.content_hash <> s.content_hash"
        );
        if ($res) $changed = (int)($res->fetch_assoc()['c'] ?? 0);

        return [
            'retrieved' => $this->lastStats['retrieved'],
            'matched' => $this->lastStats['matched'],
            'rejected' => $this->lastStats['rejected'],
            'flagged_manual_review' => $this->lastStats['flagged'],
            'staged_rows' => count($accepted),
            'changed_vs_live' => $changed,
        ];
    }

    public function publish(mysqli $conn, array $normalized): int {
        $part = $this->partitionRecords($normalized);
        $accepted = $part['accepted'];
        if (empty($accepted)) {
            return 0;
        }
        $conn->begin_transaction();
        try {
            $conn->query("DELETE FROM destination_source_checks");
            $conn->query(
                "INSERT INTO destination_source_checks
                 (destination_id, destination_name, wikidata_english_label, tamil_name, hindi_name, lat, lon, stored_lat, stored_lon, distance_m, category, osm_id, wikidata_qid, coord_flagged, diff_summary, validation_result, source_url, licence, attribution, fetched_at, verified_on, approval_status, match_confidence, content_hash)
                 SELECT destination_id, destination_name, wikidata_english_label, tamil_name, hindi_name, lat, lon, stored_lat, stored_lon, distance_m, category, osm_id, wikidata_qid, coord_flagged, diff_summary, validation_result, source_url, licence, attribution, fetched_at, verified_on, approval_status, match_confidence, content_hash
                 FROM destination_source_checks_staging"
            );
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
        return count($accepted);
    }
}
