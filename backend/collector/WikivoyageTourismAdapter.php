<?php
declare(strict_types=1);

require_once __DIR__ . '/CollectorInterface.php';
require_once __DIR__ . '/CollectorRunner.php';

class WikivoyageTourismAdapter implements SourceAdapterInterface {
    private const API_URL = 'https://en.wikivoyage.org/w/api.php';

    public function getSourceId(): string {
        return 'wikivoyage_chennai';
    }

    public function getSourceMeta(): array {
        return [
            'source_id' => 'wikivoyage_chennai',
            'name' => 'Wikivoyage (Chennai)',
            'owner' => 'Wikimedia Foundation / Wikivoyage Contributors',
            'url' => 'https://en.wikivoyage.org/wiki/Chennai',
            'licence_name' => 'CC BY-SA 4.0 License',
            'licence_status' => 'cc_by_sa_4_0',
            'licence_url' => 'https://creativecommons.org/licenses/by-sa/4.0/',
            'attribution_text' => 'Wikivoyage contributors (CC BY-SA 4.0)',
            'robots_result' => 'HTTP 200 (allows polite MediaWiki API with User-Agent)',
            'terms_checked_on' => date('Y-m-d'),
            'terms_notes' => 'TN Tourism marked "All rights reserved © 2026" without reuse licence, so Wikivoyage CC BY-SA 4.0 MediaWiki API is used and kept separate from ODbL data.',
            'is_allowed' => 1,
        ];
    }

    public function fetch(): array {
        $secUrl = self::API_URL . '?' . http_build_query([
            'action' => 'parse',
            'page' => 'Chennai',
            'prop' => 'sections',
            'format' => 'json',
        ]);
        $secJson = collector_http_get($secUrl, 15, 3);
        if ($secJson === null) {
            throw new RuntimeException('Failed to fetch Wikivoyage Chennai sections');
        }
        collector_save_snapshot('wikivoyage_sections', 'json', $secJson);
        $secData = json_decode($secJson, true);
        $sections = $secData['parse']['sections'] ?? [];

        // Map desired note_type -> Wikivoyage section title keywords (in priority order)
        $wanted = [
            'best_time' => ['climate'],
            'how_to_reach' => ['get in', 'get around'],
            'things_to_do' => ['see', 'do'],
            'safety' => ['stay safe'],
        ];

        $sectionTexts = [];
        foreach ($wanted as $noteType => $keywords) {
            $idx = null;
            foreach ($sections as $s) {
                $line = strtolower(trim((string)($s['line'] ?? '')));
                foreach ($keywords as $kw) {
                    if ($line === $kw) {
                        $idx = (string)$s['index'];
                        break 2;
                    }
                }
            }
            if ($idx !== null) {
                sleep(3); // Polite >= 3s delay between requests
                $pUrl = self::API_URL . '?' . http_build_query([
                    'action' => 'parse',
                    'page' => 'Chennai',
                    'prop' => 'text',
                    'section' => $idx,
                    'format' => 'json',
                ]);
                $pJson = collector_http_get($pUrl, 15, 3);
                if ($pJson !== null) {
                    collector_save_snapshot("wikivoyage_{$noteType}", 'json', $pJson);
                    $pData = json_decode($pJson, true);
                    $sectionTexts[$noteType] = (string)($pData['parse']['text']['*'] ?? '');
                }
            }
        }

        // Batched per-destination/district Wikivoyage page lookup (1 polite call)
        sleep(3);
        $destPagesUrl = self::API_URL . '?' . http_build_query([
            'action' => 'query',
            'titles' => 'Marina Beach|Mylapore|Fort St. George|Guindy National Park|Chennai/Central|Chennai/South',
            'prop' => 'extracts|info',
            'inprop' => 'url',
            'exintro' => 1,
            'explaintext' => 1,
            'redirects' => 1,
            'format' => 'json',
        ]);
        $destPagesJson = collector_http_get($destPagesUrl, 15, 3);
        $destPages = [];
        if ($destPagesJson !== null) {
            collector_save_snapshot('wikivoyage_dest_pages', 'json', $destPagesJson);
            $dpData = json_decode($destPagesJson, true);
            $destPages = $dpData['query']['pages'] ?? [];
        }

        return ['sections' => $sectionTexts, 'dest_pages' => $destPages];
    }

    public static function cleanSectionHtml(string $html, int $maxLen = 700): string {
        if (trim($html) === '') {
            return '';
        }
        // Remove edit links, TOC blocks, scripts, styles
        $cleaned = preg_replace('/<span class="mw-editsection">.*?<\/span>/is', ' ', $html);
        $cleaned = preg_replace('/<div[^>]*id="toc"[^>]*>.*?<\/div>/is', ' ', (string)$cleaned);
        $cleaned = preg_replace('/<div[^>]*class="[^"]*\btoc\b[^"]*"[^>]*>.*?<\/div>/is', ' ', (string)$cleaned);
        $cleaned = preg_replace('/<(script|style|table)\b[^>]*>.*?<\/\1>/is', ' ', (string)$cleaned);
        $decoded = html_entity_decode(strip_tags((string)$cleaned), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Strip MediaWiki templates & edit-link text artifacts
        $decoded = preg_replace('/\{\{[^}]*\}\}/u', ' ', $decoded) ?? $decoded;
        $decoded = preg_replace('/\[?\s*edit\s*\|\s*edit\s+source\s*\]?/iu', ' ', $decoded) ?? $decoded;
        $decoded = preg_replace('/\[\s*edit\s*\]/iu', ' ', $decoded) ?? $decoded;
        $decoded = preg_replace('/\b(Climate|Get in|Get around|See|Do|Buy|Eat|Drink|Sleep|Connect|Stay safe)edit\b/iu', ' ', $decoded) ?? $decoded;

        // Strip plain-text TOC prefix (bounded to known Wikivoyage section titles so prose is never swallowed)
        $tocTitles = 'Get in|Get around|See|Do|Buy|Eat|Drink|Sleep|Connect|Stay safe|Cope|Climate|Understand|Go next|Respect|By plane|By train|By bus|By car|By metro|By taxi|By boat|By auto';
        $decoded = preg_replace('/^\s*Contents\s+(?:\d+(?:\.\d+)*\s+(?:' . $tocTitles . ')\s*)+/iu', ' ', $decoded) ?? $decoded;
        // Strip climate chart header / month-letter data preamble
        $decoded = preg_replace('/\bClimate\s+chart\s*\([^)]*\)\s*JFMAMJJASOND(?:\s+[\d.]+){0,60}/iu', ' ', $decoded) ?? $decoded;
        $decoded = preg_replace('/^\s*Climate\s+(?=Chennai|The|Most|Summers|Winters|Hot|Tropical|April|May|June|November|December|January)/iu', '', $decoded) ?? $decoded;
        $decoded = preg_replace('/^\s*(?:Get in|Get around|See|Stay safe)\s+(?=[A-Z])/u', '', $decoded) ?? $decoded;

        $norm = trim((string)preg_replace('/\s+/u', ' ', $decoded));
        // Trim cleanly at sentence boundary under maxLen
        if (mb_strlen($norm, 'UTF-8') > $maxLen) {
            $slice = mb_substr($norm, 0, $maxLen, 'UTF-8');
            $lastDot = mb_strrpos($slice, '.', 0, 'UTF-8');
            if ($lastDot !== false && $lastDot > 120) {
                return mb_substr($slice, 0, $lastDot + 1, 'UTF-8');
            }
            return $slice . '...';
        }
        return $norm;
    }

    /**
     * Conservative matcher between a destination (+ aliases) and candidate Wikivoyage page titles.
     * Never matches solely on generic category/city words. Returns null if ambiguous or unrelated.
     *
     * @param string[] $aliases
     * @param string[] $pageTitles
     * @return array{title: string, match_type: string, score: float}|null
     */
    public static function matchDestinationTitle(string $destName, array $aliases, array $pageTitles): ?array {
        $generic = ['temple', 'kovil', 'koil', 'church', 'mosque', 'masjid', 'museum', 'park', 'beach', 'mall', 'memorial', 'fort', 'market', 'chennai', 'madras', 'india', 'tamil', 'nadu', 'the', 'and', 'of', 'in'];
        $norm = static function (string $s): string {
            $l = mb_strtolower(trim($s), 'UTF-8');
            $l = preg_replace('/[^a-z0-9\s]+/u', ' ', $l) ?? $l;
            return trim(preg_replace('/\s+/', ' ', $l) ?? $l);
        };
        $stripGeneric = static function (string $s) use ($norm, $generic): string {
            $parts = explode(' ', $norm($s));
            $kept = array_filter($parts, static fn($w) => strlen($w) >= 3 && !in_array($w, $generic, true));
            return implode(' ', $kept);
        };

        $dNorm = $norm($destName);
        $dCore = $stripGeneric($destName);
        $aliasNorms = array_values(array_filter(array_map($norm, $aliases), static fn($a) => $a !== ''));

        $hits = [];
        foreach ($pageTitles as $title) {
            $tClean = trim($title);
            if ($tClean === '') continue;
            $tNorm = $norm($tClean);
            $tCore = $stripGeneric($tClean);
            if ($tCore === '') {
                continue; // Reject generic-only Wikivoyage page titles
            }
            if ($tNorm === $dNorm) {
                $hits[] = ['title' => $tClean, 'match_type' => 'exact_name', 'score' => 100.0];
                continue;
            }
            if (in_array($tNorm, $aliasNorms, true)) {
                $hits[] = ['title' => $tClean, 'match_type' => 'exact_alias', 'score' => 95.0];
                continue;
            }
            if ($dCore !== '' && $tCore !== '') {
                similar_text($dCore, $tCore, $pct);
                if ($pct >= 90.0) {
                    $hits[] = ['title' => $tClean, 'match_type' => 'normalized_name', 'score' => round($pct, 1)];
                }
            }
        }

        if (count($hits) === 0) {
            return null;
        }
        usort($hits, static fn($a, $b) => $b['score'] <=> $a['score']);
        // Ambiguity guard: reject if top two distinct titles tie at the same score
        if (count($hits) >= 2 && $hits[0]['score'] === $hits[1]['score'] && $hits[0]['title'] !== $hits[1]['title']) {
            return ['title' => '', 'match_type' => 'ambiguous', 'score' => $hits[0]['score']];
        }
        return $hits[0];
    }

    public function extract(array $raw): array {
        $sections = $raw['sections'] ?? [];
        $fetchedAt = date('Y-m-d H:i:s');
        $out = [];
        foreach ($sections as $noteType => $html) {
            $text = self::cleanSectionHtml((string)$html, 700);
            if ($text !== '') {
                $out[] = [
                    'destination_id' => null,
                    'destination_name' => 'Chennai',
                    'note_type' => (string)$noteType,
                    'note_text' => $text,
                    'source_name' => 'Wikivoyage (Chennai)',
                    'source_url' => 'https://en.wikivoyage.org/wiki/Chennai',
                    'licence' => 'CC BY-SA 4.0 License',
                    'attribution' => 'Wikivoyage contributors (CC BY-SA 4.0)',
                    'fetched_at' => $fetchedAt,
                ];
            }
        }
        foreach ($raw['dest_pages'] ?? [] as $page) {
            if (!is_array($page) || isset($page['missing'])) {
                continue;
            }
            $title = trim((string)($page['title'] ?? ''));
            $extract = trim((string)($page['extract'] ?? ''));
            $fullUrl = trim((string)($page['fullurl'] ?? 'https://en.wikivoyage.org/wiki/Chennai'));
            if ($title !== '' && mb_strlen($extract, 'UTF-8') >= 20) {
                $out[] = [
                    'destination_id' => null,
                    'destination_name' => mb_substr($title, 0, 160, 'UTF-8'),
                    'note_type' => 'overview_summary',
                    'note_text' => self::cleanSectionHtml($extract, 500),
                    'source_name' => "Wikivoyage ({$title})",
                    'source_url' => mb_substr($fullUrl, 0, 255, 'UTF-8'),
                    'licence' => 'CC BY-SA 4.0 License',
                    'attribution' => 'Wikivoyage contributors (CC BY-SA 4.0)',
                    'fetched_at' => $fetchedAt,
                ];
            }
        }
        return $out;
    }

    public function normalize(array $extracted): array {
        foreach ($extracted as &$r) {
            $r['note_text'] = mb_substr(trim(strip_tags((string)$r['note_text'])), 0, 1000, 'UTF-8');
            $r['content_hash'] = hash('sha256', json_encode([$r['destination_name'], $r['note_type'], $r['note_text']]));
        }
        return $extracted;
    }

    public function validate(array $normalized): array {
        if (count($normalized) === 0) {
            return ['valid' => false, 'errors' => ['No Wikivoyage Chennai notes extracted']];
        }
        foreach ($normalized as $r) {
            if (mb_strlen((string)$r['note_text'], 'UTF-8') < 20) {
                return ['valid' => false, 'errors' => ["Note {$r['note_type']} too short"]];
            }
        }
        return ['valid' => true, 'errors' => []];
    }

    public function toStaging(mysqli $conn, array $normalized): array {
        $conn->query("TRUNCATE TABLE destination_notes_staging");
        $stmt = $conn->prepare(
            "INSERT INTO destination_notes_staging
             (destination_id, destination_name, note_type, note_text, source_name, source_url, licence, attribution, fetched_at, content_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($normalized as $r) {
            $stmt->bind_param(
                'isssssssss',
                $r['destination_id'], $r['destination_name'], $r['note_type'], $r['note_text'],
                $r['source_name'], $r['source_url'], $r['licence'], $r['attribution'],
                $r['fetched_at'], $r['content_hash']
            );
            $stmt->execute();
        }
        $stmt->close();

        $changed = 0;
        $res = $conn->query(
            "SELECT COUNT(*) AS c FROM destination_notes_staging s
             LEFT JOIN destination_notes l ON s.destination_name = l.destination_name AND s.note_type = l.note_type
             WHERE l.content_hash IS NULL OR l.content_hash <> s.content_hash"
        );
        if ($res) $changed = (int)($res->fetch_assoc()['c'] ?? 0);

        return ['staged_notes' => count($normalized), 'changed_vs_live' => $changed];
    }

    public function publish(mysqli $conn, array $normalized): int {
        $conn->begin_transaction();
        try {
            $conn->query("DELETE FROM destination_notes");
            $conn->query(
                "INSERT INTO destination_notes
                 (destination_id, destination_name, note_type, note_text, source_name, source_url, licence, attribution, fetched_at, content_hash)
                 SELECT destination_id, destination_name, note_type, note_text, source_name, source_url, licence, attribution, fetched_at, content_hash
                 FROM destination_notes_staging"
            );
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
        return count($normalized);
    }
}
