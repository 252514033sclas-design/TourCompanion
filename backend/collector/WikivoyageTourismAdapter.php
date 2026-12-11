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
        // Remove edit links, scripts, styles
        $cleaned = preg_replace('/<span class="mw-editsection">.*?<\/span>/is', '', $html);
        $cleaned = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', (string)$cleaned);
        $decoded = html_entity_decode(strip_tags((string)$cleaned), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $norm = trim((string)preg_replace('/\s+/', ' ', $decoded));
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
