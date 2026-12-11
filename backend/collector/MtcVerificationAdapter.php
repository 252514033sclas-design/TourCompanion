<?php
declare(strict_types=1);

require_once __DIR__ . '/CollectorInterface.php';
require_once __DIR__ . '/CollectorRunner.php';

class MtcVerificationAdapter implements SourceAdapterInterface {
    private const ROUTEWISE_URL = 'https://mtcbus.tn.gov.in/Home/routewiseinfo';
    private const ORIGIN_URL = 'https://mtcbus.tn.gov.in/Home/getoriginbyroute';

    private mysqli $conn;
    private int $maxRoutes;

    public function __construct(mysqli $conn, int $maxRoutes = 15) {
        $this->conn = $conn;
        $this->maxRoutes = $maxRoutes;
    }

    public function getSourceId(): string {
        return 'mtc_chennai';
    }

    public static function normalizeRouteCode(string $raw): string {
        // Strip depot/service suffixes like CT7, CT5, ET, LSS, DELUXE, AC
        $upper = strtoupper(trim($raw));
        if (preg_match('/^([A-Z]*[0-9]{1,3}[A-Z]*)\b/', $upper, $m)) {
            return $m[1];
        }
        return $upper;
    }

    public function getSourceMeta(): array {
        return [
            'source_id' => 'mtc_chennai',
            'name' => 'MTC Chennai',
            'owner' => 'Metropolitan Transport Corporation (Chennai) Ltd.',
            'url' => 'https://mtcbus.tn.gov.in/Home/routewiseinfo',
            'licence_name' => 'No licence stated - public information, attribution given',
            'licence_status' => 'no_open_licence',
            'licence_url' => 'https://mtcbus.tn.gov.in/Home/routewiseinfo',
            'attribution_text' => 'Updated <date> - Source: MTC Chennai',
            'robots_result' => 'HTTP 404 (no Disallow directives)',
            'terms_checked_on' => date('Y-m-d'),
            'terms_notes' => 'Fresh CSRF+session per run; strict TLS enforced; queries only app-used routes (>=3s delay) and compares against GTFS without overwriting.',
            'is_allowed' => 1,
        ];
    }

    /**
     * Select routes from recent_queries/answers + verified app core routes (from GTFS).
     */
    private function selectRoutesToVerify(): array {
        $routes = [];
        // 1. Check routes mentioned in recent query_logs (if any)
        try {
            $res = $this->conn->query("SELECT answer FROM query_logs ORDER BY id DESC LIMIT 20");
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    if (preg_match_all('/\bBus\s+([0-9]{1,3}[A-Z0-9]*)/i', (string)$row['answer'], $m)) {
                        foreach ($m[1] as $rt) {
                            $routes[] = strtoupper($rt);
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            // Non-fatal if query_logs has no bus answers yet
        }
        // 2. Supplement with core GTFS bus routes from transport_routes (route_type = 3)
        $gtfsRes = $this->conn->query(
            "SELECT DISTINCT route_short_name, route_long_name
             FROM transport_routes
             WHERE route_type = 3 AND route_short_name REGEXP '^[0-9]{2,3}[A-Z]?$'
             ORDER BY LENGTH(route_short_name), route_short_name
             LIMIT 25"
        );
        $gtfsMap = [];
        if ($gtfsRes) {
            while ($row = $gtfsRes->fetch_assoc()) {
                $sn = strtoupper(trim((string)$row['route_short_name']));
                $gtfsMap[$sn][] = (string)$row['route_long_name'];
            }
        }
        foreach (array_keys($gtfsMap) as $sn) {
            $routes[] = $sn;
        }
        $selected = array_slice(array_values(array_unique($routes)), 0, $this->maxRoutes);

        // Fetch GTFS descriptions for selected routes (matching exact or suffix variants like "101X CT7")
        $out = [];
        foreach ($selected as $sn) {
            $base = self::normalizeRouteCode((string)$sn);
            $likePrefix = $base . ' %';
            $stmt = $this->conn->prepare("SELECT route_short_name, route_long_name FROM transport_routes WHERE route_type = 3 AND (route_short_name = ? OR route_short_name LIKE ?) LIMIT 5");
            $stmt->bind_param('ss', $base, $likePrefix);
            $stmt->execute();
            $r = $stmt->get_result();
            $longs = [];
            while ($row = $r->fetch_assoc()) {
                $longs[] = trim((string)$row['route_short_name'] . ': ' . (string)$row['route_long_name']);
            }
            $stmt->close();
            $out[] = ['route' => $base, 'our_variants' => $longs];
        }
        return $out;
    }

    public static function parseOriginOptions(string $html): array {
        $origins = [];
        if (preg_match_all('/<option[^>]*>(.*?)<\/option>/is', $html, $m)) {
            foreach ($m[1] as $raw) {
                $clean = trim(strip_tags(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                if ($clean !== '' && strpos($clean, '--') === false && $clean !== '0') {
                    $origins[] = $clean;
                }
            }
        }
        return array_values(array_unique($origins));
    }

    public function fetch(): array {
        $selected = $this->selectRoutesToVerify();
        if (empty($selected)) {
            throw new RuntimeException('No MTC routes selected for verification');
        }

        // Fresh session cookie + CSRF token with strict TLS verification (project-specific MTC CA bundle)
        $cookieFile = tempnam(sys_get_temp_dir(), 'mtc_cookie_');
        $caBundle = __DIR__ . '/../certs/mtcbus-ca-bundle.pem';
        if (!is_file($caBundle)) {
            $caBundle = 'C:\\xampp\\php\\extras\\ssl\\cacert.pem';
        }
        $ch = curl_init(self::ROUTEWISE_URL);
        $curlOpts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => COLLECTOR_USER_AGENT,
            CURLOPT_COOKIEJAR => $cookieFile,
            CURLOPT_COOKIEFILE => $cookieFile,
        ];
        if (is_file($caBundle)) {
            $curlOpts[CURLOPT_CAINFO] = $caBundle;
        }
        curl_setopt_array($ch, $curlOpts);
        $homeHtml = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $sslErr = curl_error($ch);
        curl_close($ch);

        if (!is_string($homeHtml) || $code !== 200) {
            @unlink($cookieFile);
            throw new RuntimeException("Failed loading MTC routewiseinfo (HTTP {$code}; {$sslErr})");
        }
        collector_save_snapshot('mtc_routewise', 'html', $homeHtml);

        $csrf = '';
        if (preg_match('/name=["\']csrf_test_name["\']\s+value=["\']([^"\']+)["\']/i', $homeHtml, $cm)) {
            $csrf = $cm[1];
        }
        if ($csrf === '') {
            @unlink($cookieFile);
            throw new RuntimeException('Could not extract fresh MTC CSRF token');
        }

        $results = [];
        foreach ($selected as $idx => $item) {
            sleep(3); // Polite >= 3s delay before each route AJAX query
            $route = $item['route'];
            $url = self::ORIGIN_URL . '?' . http_build_query([
                'csrf_test_name' => $csrf,
                'selroute' => $route,
                'selfrom' => '',
                'selto' => '',
            ]);
            $ch2 = curl_init($url);
            $opts2 = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_COOKIEFILE => $cookieFile,
                CURLOPT_HTTPHEADER => [
                    'User-Agent: ' . COLLECTOR_USER_AGENT,
                    'X-Requested-With: XMLHttpRequest',
                    'Referer: ' . self::ROUTEWISE_URL,
                ],
            ];
            if (is_file($caBundle)) {
                $opts2[CURLOPT_CAINFO] = $caBundle;
            }
            curl_setopt_array($ch2, $opts2);
            $ajaxHtml = curl_exec($ch2);
            curl_close($ch2);
            $results[] = [
                'route' => $route,
                'our_variants' => $item['our_variants'],
                'official_html' => is_string($ajaxHtml) ? $ajaxHtml : '',
            ];
        }
        @unlink($cookieFile);

        return ['routes' => $results];
    }

    public function extract(array $raw): array {
        $checkedOn = date('Y-m-d H:i:s');
        $out = [];
        foreach ($raw['routes'] ?? [] as $item) {
            $route = (string)$item['route'];
            $ourVariants = $item['our_variants'] ?? [];
            $officialOrigins = self::parseOriginOptions((string)($item['official_html'] ?? ''));

            $ourStr = !empty($ourVariants) ? implode(' | ', array_slice($ourVariants, 0, 3)) : 'Not in GTFS';
            $offStr = !empty($officialOrigins) ? ('Origins: ' . implode(', ', $officialOrigins)) : 'No official origin returned';

            // Match if official origins overlap with our GTFS route_long_name tokens
            $isMatch = 0;
            if (!empty($ourVariants) && !empty($officialOrigins)) {
                $ourUpper = strtoupper($ourStr);
                foreach ($officialOrigins as $orig) {
                    $token = preg_replace('/\bB\.?S\.?\b/i', '', strtoupper($orig));
                    $token = trim((string)preg_replace('/[^A-Z0-9 ]/', ' ', (string)$token));
                    $firstWord = explode(' ', $token)[0] ?? '';
                    if (strlen($firstWord) >= 4 && strpos($ourUpper, $firstWord) !== false) {
                        $isMatch = 1;
                        break;
                    }
                }
            }

            $out[] = [
                'route_short_name' => $route,
                'our_data' => $ourStr,
                'official_data' => $offStr,
                'is_match' => $isMatch,
                'checked_on' => $checkedOn,
                'source_name' => 'MTC Chennai',
                'source_url' => self::ROUTEWISE_URL,
            ];
        }
        return $out;
    }

    public function normalize(array $extracted): array {
        foreach ($extracted as &$r) {
            $r['route_short_name'] = mb_substr(trim($r['route_short_name']), 0, 50, 'UTF-8');
            $r['our_data'] = mb_substr(trim(strip_tags($r['our_data'])), 0, 500, 'UTF-8');
            $r['official_data'] = mb_substr(trim(strip_tags($r['official_data'])), 0, 500, 'UTF-8');
            $r['content_hash'] = hash('sha256', json_encode([$r['route_short_name'], $r['our_data'], $r['official_data'], $r['is_match']]));
        }
        return $extracted;
    }

    public function validate(array $normalized): array {
        if (count($normalized) === 0) {
            return ['valid' => false, 'errors' => ['No MTC routes verified']];
        }
        foreach ($normalized as $r) {
            if ($r['route_short_name'] === '') {
                return ['valid' => false, 'errors' => ['Empty route_short_name']];
            }
        }
        return ['valid' => true, 'errors' => []];
    }

    public function toStaging(mysqli $conn, array $normalized): array {
        $conn->query("TRUNCATE TABLE transport_verification_staging");
        $stmt = $conn->prepare(
            "INSERT INTO transport_verification_staging
             (route_short_name, our_data, official_data, is_match, checked_on, source_name, source_url, content_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $matches = 0;
        foreach ($normalized as $r) {
            if ($r['is_match']) $matches++;
            $stmt->bind_param(
                'sssissss',
                $r['route_short_name'], $r['our_data'], $r['official_data'],
                $r['is_match'], $r['checked_on'], $r['source_name'], $r['source_url'], $r['content_hash']
            );
            $stmt->execute();
        }
        $stmt->close();

        return ['routes_checked' => count($normalized), 'matched' => $matches];
    }

    public function publish(mysqli $conn, array $normalized): int {
        $conn->begin_transaction();
        try {
            $conn->query("DELETE FROM transport_verification");
            $conn->query(
                "INSERT INTO transport_verification
                 (route_short_name, our_data, official_data, is_match, checked_on, source_name, source_url, content_hash)
                 SELECT route_short_name, our_data, official_data, is_match, checked_on, source_name, source_url, content_hash
                 FROM transport_verification_staging"
            );
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
        return count($normalized);
    }
}
