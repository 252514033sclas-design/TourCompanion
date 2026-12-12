<?php
declare(strict_types=1);

/**
 * Pure & reusable helpers for TourCompanion Phase 1-5 Destination Expansion.
 * All parsing/filtering/dedupe/scoring functions are deterministic and fixture-testable.
 */
final class CandidateDiscovery
{
    // Chennai Metropolitan Area bounding box
    public const LAT_MIN = 12.80;
    public const LAT_MAX = 13.28;
    public const LON_MIN = 79.95;
    public const LON_MAX = 80.38;

    public const USER_AGENT = 'TourCompanion-Semmozhi/1.0 (Academic Chennai Travel Project; https://github.com/252514033sclas-design/TourCompanion)';

    /**
     * Wikidata class QID => normalized TourCompanion category label.
     */
    public static function categories(): array
    {
        return [
            'Q570116'  => 'Tourist Attraction',
            'Q842402'  => 'Temple',
            'Q16970'   => 'Church',
            'Q32815'   => 'Mosque',
            'Q40080'   => 'Beach',
            'Q33506'   => 'Museum',
            'Q22698'   => 'Park',
            'Q43501'   => 'Zoo & Wildlife',
            'Q57821'   => 'Fort / Heritage',
            'Q11315'   => 'Shopping Mall',
            'Q5003624' => 'Memorial',
            'Q148319'  => 'Science / Planetarium',
            'Q132241'  => 'Market',
        ];
    }

    public static function buildCategorySparql(string $classQid, int $limit = 60): string
    {
        return <<<SPARQL
SELECT DISTINCT ?item ?itemLabel ?taLabel ?hiLabel ?desc ?coord ?sitelinks ?hasWp ?hasWv ?areaLabel WHERE {
  SERVICE wikibase:around {
    ?item wdt:P625 ?coord .
    bd:serviceParam wikibase:center "Point(80.2707 13.0827)"^^geo:wktLiteral .
    bd:serviceParam wikibase:radius "30" .
  }
  ?item wdt:P31/wdt:P279* wd:{$classQid} .
  ?item rdfs:label ?itemLabel . FILTER(LANG(?itemLabel) = "en")
  OPTIONAL { ?item rdfs:label ?taLabel . FILTER(LANG(?taLabel) = "ta") }
  OPTIONAL { ?item rdfs:label ?hiLabel . FILTER(LANG(?hiLabel) = "hi") }
  OPTIONAL { ?item schema:description ?desc . FILTER(LANG(?desc) = "en") }
  OPTIONAL { ?item wikibase:sitelinks ?sitelinks . }
  OPTIONAL { ?item wdt:P131 ?area . ?area rdfs:label ?areaLabel . FILTER(LANG(?areaLabel) = "en") }
  BIND(EXISTS { ?wp schema:about ?item ; schema:isPartOf <https://en.wikipedia.org/> } AS ?hasWp)
  BIND(EXISTS { ?wv schema:about ?item ; schema:isPartOf <https://en.wikivoyage.org/> } AS ?hasWv)
}
ORDER BY DESC(?sitelinks)
LIMIT {$limit}
SPARQL;
    }

    public static function inChennaiBounds(float $lat, float $lon): bool
    {
        return $lat >= self::LAT_MIN && $lat <= self::LAT_MAX
            && $lon >= self::LON_MIN && $lon <= self::LON_MAX;
    }

    public static function haversineMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
        return 2 * $r * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
    }

    public static function normalizeName(string $name): string
    {
        $s = mb_strtolower(trim($name), 'UTF-8');
        $s = preg_replace('/[^a-z0-9\s]+/u', ' ', $s) ?? $s;
        $s = preg_replace('/\b(the|chennai|madras|temple|arulmigu|sri|shri|st|saint)\b/u', ' ', $s) ?? $s;
        return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
    }

    public static function isValidTamil(string $text): bool
    {
        return $text !== '' && preg_match('/[\x{0B80}-\x{0BFF}]/u', $text) === 1;
    }

    public static function isValidHindi(string $text): bool
    {
        return $text !== '' && preg_match('/[\x{0900}-\x{097F}]/u', $text) === 1;
    }

    /**
     * Parse Wikidata SPARQL JSON response into normalized candidate records.
     */
    public static function extractBindings(string $json, string $category): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || !isset($decoded['results']['bindings']) || !is_array($decoded['results']['bindings'])) {
            throw new RuntimeException('Malformed Wikidata SPARQL JSON response');
        }

        $out = [];
        foreach ($decoded['results']['bindings'] as $b) {
            $itemUri = (string)($b['item']['value'] ?? '');
            if (!preg_match('/\/(Q\d+)$/', $itemUri, $m)) {
                continue;
            }
            $qid = $m[1];
            $enLabel = trim((string)($b['itemLabel']['value'] ?? ''));
            if ($enLabel === '' || preg_match('/^Q\d+$/', $enLabel)) {
                continue;
            }

            $coordStr = (string)($b['coord']['value'] ?? '');
            if (!preg_match('/Point\(([0-9.\-]+)\s+([0-9.\-]+)\)/i', $coordStr, $cm)) {
                continue;
            }
            $lon = (float)$cm[1];
            $lat = (float)$cm[2];

            $taRaw = trim((string)($b['taLabel']['value'] ?? ''));
            $hiRaw = trim((string)($b['hiLabel']['value'] ?? ''));
            $ta = self::isValidTamil($taRaw) ? mb_substr($taRaw, 0, 180) : null;
            $hi = self::isValidHindi($hiRaw) ? mb_substr($hiRaw, 0, 180) : null;

            $desc = trim(strip_tags((string)($b['desc']['value'] ?? '')));
            if (mb_strlen($desc) > 400) {
                $desc = mb_substr($desc, 0, 397) . '...';
            }

            $sitelinks = (int)($b['sitelinks']['value'] ?? 0);
            $hasWp = strtolower((string)($b['hasWp']['value'] ?? 'false')) === 'true' ? 1 : 0;
            $hasWv = strtolower((string)($b['hasWv']['value'] ?? 'false')) === 'true' ? 1 : 0;
            $area = trim((string)($b['areaLabel']['value'] ?? ''));
            if ($area === '' || preg_match('/^Q\d+$/', $area) || strcasecmp($area, 'Chennai') === 0) {
                $area = null;
            }

            $out[] = [
                'qid'            => $qid,
                'en_label'       => mb_substr($enLabel, 0, 180),
                'ta_label'       => $ta,
                'hi_label'       => $hi,
                'description'    => $desc !== '' ? $desc : null,
                'latitude'       => round($lat, 7),
                'longitude'      => round($lon, 7),
                'category'       => $category,
                'sitelinks'      => $sitelinks,
                'has_wikipedia'  => $hasWp,
                'has_wikivoyage' => $hasWv,
                'area'           => $area !== null ? mb_substr($area, 0, 120) : null,
                'district'       => 'Chennai',
                'source_url'     => "https://www.wikidata.org/wiki/{$qid}",
            ];
        }
        return $out;
    }

    /**
     * Score candidate quality for review ordering (0..100 scale).
     */
    public static function scoreCandidate(array $c): float
    {
        $sitelinks = (int)($c['sitelinks'] ?? 0);
        $score = min(40.0, $sitelinks * 3.0);
        if (!empty($c['has_wikipedia'])) $score += 20.0;
        if (!empty($c['has_wikivoyage'])) $score += 15.0;
        if (!empty($c['description'])) $score += 8.0;
        if (!empty($c['ta_label'])) $score += 5.0;
        if (!empty($c['hi_label'])) $score += 2.0;

        $cat = (string)($c['category'] ?? '');
        $highValue = ['Shopping Mall', 'Beach', 'Museum', 'Fort / Heritage', 'Memorial', 'Zoo & Wildlife', 'Science / Planetarium', 'Park', 'Tourist Attraction'];
        if (in_array($cat, $highValue, true)) {
            $score += 10.0;
        } else {
            $score += 5.0;
        }
        return round(min(100.0, $score), 2);
    }

    /**
     * Deduplicate candidates against existing destinations and among each other.
     * Flags duplicates instead of dropping silently.
     *
     * @param array<int, array<string, mixed>> $candidates
     * @param array<int, array<string, mixed>> $existingDestinations
     * @return array<int, array<string, mixed>>
     */
    public static function dedupeCandidates(array $candidates, array $existingDestinations): array
    {
        // Sort highest score first so strongest candidate stays primary among duplicates
        usort($candidates, static function (array $a, array $b): int {
            return ($b['score'] ?? 0) <=> ($a['score'] ?? 0);
        });

        $existingNorm = [];
        foreach ($existingDestinations as $ex) {
            $existingNorm[] = [
                'id'   => (int)$ex['id'],
                'name' => (string)$ex['name'],
                'norm' => self::normalizeName((string)$ex['name']),
                'lat'  => isset($ex['latitude']) ? (float)$ex['latitude'] : null,
                'lon'  => isset($ex['longitude']) ? (float)$ex['longitude'] : null,
                'qid'  => isset($ex['qid']) ? (string)$ex['qid'] : '',
            ];
        }

        $seenQids = [];
        $seenAccepted = [];
        $result = [];

        foreach ($candidates as $c) {
            $qid = (string)$c['qid'];
            if (isset($seenQids[$qid])) {
                continue; // Exact same QID returned by two overlapping Wikidata categories
            }
            $seenQids[$qid] = true;

            $cNorm = self::normalizeName((string)$c['en_label']);
            $cLat = (float)$c['latitude'];
            $cLon = (float)$c['longitude'];
            $isDup = 0;
            $dupOfId = null;
            $dupReason = null;

            // 1. Check against existing 56 destinations
            foreach ($existingNorm as $ex) {
                if ($ex['qid'] !== '' && $ex['qid'] === $qid) {
                    $isDup = 1;
                    $dupOfId = $ex['id'];
                    $dupReason = "Same Wikidata QID as existing #{$ex['id']} ({$ex['name']})";
                    break;
                }
                if ($ex['lat'] !== null && $ex['lon'] !== null) {
                    $dist = self::haversineMeters($cLat, $cLon, $ex['lat'], $ex['lon']);
                    if ($dist < 150.0) {
                        $isDup = 1;
                        $dupOfId = $ex['id'];
                        $dupReason = sprintf("Within %.0f m of existing #%d (%s)", $dist, $ex['id'], $ex['name']);
                        break;
                    }
                }
                if ($cNorm !== '' && $ex['norm'] !== '') {
                    similar_text($cNorm, $ex['norm'], $pct);
                    if ($cNorm === $ex['norm'] || $pct >= 88.0) {
                        $isDup = 1;
                        $dupOfId = $ex['id'];
                        $dupReason = sprintf("Name match (%.0f%%) with existing #%d (%s)", $pct, $ex['id'], $ex['name']);
                        break;
                    }
                }
            }

            // 2. Check against already-seen non-duplicate candidates
            if (!$isDup) {
                foreach ($seenAccepted as $prev) {
                    $dist = self::haversineMeters($cLat, $cLon, (float)$prev['latitude'], (float)$prev['longitude']);
                    if ($dist < 150.0) {
                        $isDup = 1;
                        $dupReason = sprintf("Within %.0f m of candidate %s (%s)", $dist, $prev['qid'], $prev['en_label']);
                        break;
                    }
                    $pNorm = self::normalizeName((string)$prev['en_label']);
                    if ($cNorm !== '' && $pNorm !== '') {
                        similar_text($cNorm, $pNorm, $pct);
                        if ($cNorm === $pNorm || $pct >= 90.0) {
                            $isDup = 1;
                            $dupReason = sprintf("Name match (%.0f%%) with candidate %s (%s)", $pct, $prev['qid'], $prev['en_label']);
                            break;
                        }
                    }
                }
            }

            if (!$isDup) {
                $seenAccepted[] = $c;
            }

            $c['is_duplicate'] = $isDup;
            $c['duplicate_of_id'] = $dupOfId;
            $c['duplicate_reason'] = $dupReason;
            $result[] = $c;
        }

        return $result;
    }

    /**
     * Build English spelling variants, Tamil/Hindi labels, and common short aliases.
     */
    public static function buildAliases(array $row): array
    {
        $aliases = [];
        $en = trim((string)($row['en_label'] ?? $row['name'] ?? ''));
        if ($en !== '') {
            $aliases[] = ['alias' => $en, 'language' => 'en'];
            // Drop ", Chennai" suffix or parenthetical qualifiers
            $short = trim((string)preg_replace('/\s*\([^)]*\)\s*/', ' ', $en));
            $short = trim((string)preg_replace('/,?\s*chennai$/i', '', $short));
            if ($short !== '' && strcasecmp($short, $en) !== 0) {
                $aliases[] = ['alias' => $short, 'language' => 'en'];
            }
            // St. <-> Saint variant
            if (preg_match('/^St\.\s+/i', $en)) {
                $aliases[] = ['alias' => preg_replace('/^St\.\s+/i', 'Saint ', $en), 'language' => 'en'];
            } elseif (preg_match('/^Saint\s+/i', $en)) {
                $aliases[] = ['alias' => preg_replace('/^Saint\s+/i', 'St. ', $en), 'language' => 'en'];
            }
            // Strip leading "Arulmigu " / "Sri "
            $stripped = trim((string)preg_replace('/^(?:Arulmigu|Sri|Shri)\s+/i', '', $short));
            if ($stripped !== '' && strcasecmp($stripped, $short) !== 0 && mb_strlen($stripped) >= 4) {
                $aliases[] = ['alias' => $stripped, 'language' => 'en'];
            }
        }
        $ta = trim((string)($row['ta_label'] ?? $row['name_ta'] ?? ''));
        if (self::isValidTamil($ta)) {
            $aliases[] = ['alias' => $ta, 'language' => 'ta'];
        }
        $hi = trim((string)($row['hi_label'] ?? $row['name_hi'] ?? ''));
        if (self::isValidHindi($hi)) {
            $aliases[] = ['alias' => $hi, 'language' => 'hi'];
        }

        // Dedupe case-insensitively
        $seen = [];
        $final = [];
        foreach ($aliases as $a) {
            $k = mb_strtolower($a['alias'], 'UTF-8');
            if ($k === '' || isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $final[] = $a;
        }
        return $final;
    }

    /**
     * Validate a row from completed verify_top_places.csv before upgrading statuses.
     */
    public static function validateVerificationRow(array $row): array
    {
        $errors = [];
        $timings = trim((string)($row['timings'] ?? ''));
        $entryFee = trim((string)($row['entry_fee'] ?? ''));
        $sourceUrl = trim((string)($row['source_url'] ?? ''));
        $verifiedOn = trim((string)($row['verified_on'] ?? ''));

        if ($timings === '' && $entryFee === '') {
            return ['valid' => false, 'skip' => true, 'errors' => ['Empty row']];
        }
        if ($timings !== '' && !preg_match('/(\d{1,2}(:\d{2})?\s*(AM|PM|am|pm)|24\s*hours?|open\s*all\s*day|closed)/i', $timings)) {
            $errors[] = "Invalid timings format: {$timings}";
        }
        if ($entryFee !== '') {
            if (preg_match('/-\s*\d+/', $entryFee)) {
                $errors[] = "Negative entry fee not allowed: {$entryFee}";
            } elseif (!preg_match('/^(free|nil|0|no\s+entry\s+fee|rs\.?|inr|₹|\d+)/i', $entryFee)) {
                $errors[] = "Invalid entry fee format: {$entryFee}";
            }
        }
        if ($sourceUrl === '' || !filter_var($sourceUrl, FILTER_VALIDATE_URL) || !preg_match('/^https?:\/\//i', $sourceUrl)) {
            $errors[] = "Valid http(s) source_url required";
        }
        if ($verifiedOn === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $verifiedOn)) {
            $errors[] = "Valid YYYY-MM-DD verified_on required";
        }

        return ['valid' => empty($errors), 'skip' => false, 'errors' => $errors];
    }

    /**
     * Export candidates to CSV sorted by score DESC with blank decision column.
     */
    public static function exportCandidatesCsv(array $candidates, string $path): int
    {
        $fp = fopen($path, 'w');
        if (!$fp) {
            throw new RuntimeException("Cannot open CSV for writing: {$path}");
        }
        fputcsv($fp, [
            'decision', 'qid', 'score', 'is_duplicate', 'duplicate_reason',
            'en_label', 'ta_label', 'hi_label', 'category', 'area', 'district',
            'latitude', 'longitude', 'sitelinks', 'has_wikipedia', 'has_wikivoyage',
            'description', 'source_url'
        ]);
        $count = 0;
        foreach ($candidates as $c) {
            fputcsv($fp, [
                '',
                $c['qid'],
                $c['score'],
                $c['is_duplicate'],
                $c['duplicate_reason'] ?? '',
                $c['en_label'],
                $c['ta_label'] ?? '',
                $c['hi_label'] ?? '',
                $c['category'],
                $c['area'] ?? '',
                $c['district'] ?? 'Chennai',
                $c['latitude'],
                $c['longitude'],
                $c['sitelinks'],
                $c['has_wikipedia'],
                $c['has_wikivoyage'],
                $c['description'] ?? '',
                $c['source_url'],
            ]);
            $count++;
        }
        fclose($fp);
        return $count;
    }

    /**
     * Clean stop/station names (mirrors Android NameFormatter.clean).
     */
    public static function cleanStopName(string $name): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $name) ?? $name);
        if ($clean === '') return '';
        if ($clean === strtoupper($clean)) {
            $clean = mb_convert_case($clean, MB_CASE_TITLE, 'UTF-8');
        }
        return str_replace(['B.S', 'B.s', 'Mt Road'], ['Bus Stand', 'Bus Stand', 'Mount Road'], $clean);
    }
}
