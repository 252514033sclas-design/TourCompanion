<?php
declare(strict_types=1);

function mtcHttpGet(string $url, string $cookieFile, bool $isAjax = false): string {
    $ch = curl_init($url);
    $caBundle = __DIR__ . '/../certs/mtcbus-ca-bundle.pem';
    if (!is_file($caBundle)) {
        $caBundle = 'C:\\xampp\\php\\extras\\ssl\\cacert.pem';
    }
    $headers = [
        'User-Agent: TourCompanion-Chennai/1.0 (+local-student-project)',
    ];
    if ($isAjax) {
        $headers[] = 'X-Requested-With: XMLHttpRequest';
        $headers[] = 'Referer: https://mtcbus.tn.gov.in/Home/routewiseinfo';
    }
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_HTTPHEADER => $headers,
    ];
    if (is_file($caBundle)) {
        $opts[CURLOPT_CAINFO] = $caBundle;
    }
    curl_setopt_array($ch, $opts);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($res) || $code !== 200) {
        throw new RuntimeException("MTC upstream error (HTTP {$code}" . ($err !== '' ? ": {$err}" : '') . ")");
    }
    return $res;
}

function fetchMtcSessionCsrf(string $cookieFile): string {
    $html = mtcHttpGet('https://mtcbus.tn.gov.in/Home/routewiseinfo', $cookieFile, false);
    if (preg_match('/name=["\']csrf_test_name["\']\s+value=["\']([^"\']+)["\']/i', $html, $m)) {
        return $m[1];
    }
    throw new RuntimeException("Unable to extract fresh MTC CSRF token");
}

function fetchMtcEndpoint(string $endpoint, array $params, string $cookieFile = ''): string {
    $url = "https://mtcbus.tn.gov.in/Home/" . $endpoint . "?" . http_build_query($params);
    return mtcHttpGet($url, $cookieFile, true);
}

function parseMtcOptions(string $html): array {
    $results = [];
    if (preg_match_all('/<option[^>]*value=["\']([^"\']*)["\'][^>]*>(.*?)<\/option>/is', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $match) {
            $val = trim($match[1]);
            $text = trim(strip_tags($match[2]));
            $cand = $val !== '' ? $val : $text;
            if ($cand !== '' && $cand !== '0' && stripos($cand, '--') === false) {
                $results[] = $cand;
            }
        }
    }
    return array_values(array_unique($results));
}

function parseMtcTimings(string $html): array {
    $times = [];
    $content = explode('^', $html)[0] ?? $html;
    if (preg_match_all('/\b([01]?[0-9]|2[0-3]):([0-5][0-9])\b/', $content, $m)) {
        foreach ($m[0] as $t) {
            $times[] = $t;
        }
    }
    return array_values(array_unique($times));
}

function formatOriginDisplay(string $raw): string {
    $trimmed = trim($raw);
    $cleaned = trim(preg_replace('/(?i)\bB\.?S\.?$/', '', $trimmed));
    $words = preg_split('/\s+/', $cleaned);
    $formatted = array_map(function($w) {
        if (strcasecmp($w, 'M.G.R.CENTRAL') === 0) return 'M.G.R. Central';
        return ucfirst(strtolower($w));
    }, $words);
    return implode(' ', $formatted);
}

function get_mtc_timing_payload(string $route, string $from = '', string $to = ''): array {
    $route = strtoupper(trim($route));
    $from = trim($from);
    $to = trim($to);
    $cacheDir = __DIR__ . '/../scrapers/snapshots';
    $cacheFile = $cacheDir . '/mtc_timing_' . md5(strtolower($route . '|' . $from . '|' . $to)) . '.json';
    $cookieFile = tempnam(sys_get_temp_dir(), 'mtc_api_cookie_');

    try {
        $csrfToken = fetchMtcSessionCsrf($cookieFile);

        $originHtml = fetchMtcEndpoint('getoriginbyroute', [
            'csrf_test_name' => $csrfToken,
            'selroute' => $route,
            'selfrom' => '',
            'selto' => ''
        ], $cookieFile);
        $origins = parseMtcOptions($originHtml);
        if (empty($origins)) {
            @unlink($cookieFile);
            return ['http_code' => 200, 'status' => 'error', 'message' => "No origins found for route {$route}"];
        }

        $selectedOrigin = '';
        if ($from === '') {
            if (count($origins) === 1) {
                $selectedOrigin = $origins[0];
            } else {
                @unlink($cookieFile);
                $examples = array_slice($origins, 0, 2);
                $formattedExamples = array_map('formatOriginDisplay', $examples);
                $exampleStr = implode(' or ', $formattedExamples);
                return [
                    'http_code' => 200,
                    'status' => 'multiple_origins',
                    'route' => $route,
                    'origins' => $origins,
                    'message' => "Route {$route} has multiple starting points. Please specify a starting point, such as {$exampleStr}.",
                    'cached_at' => date('Y-m-d H:i:s'),
                    'source' => 'official_mtc_scheduled',
                ];
            }
        } else {
            foreach ($origins as $orig) {
                if (stripos($orig, $from) !== false || stripos($from, $orig) !== false) {
                    $selectedOrigin = $orig;
                    break;
                }
            }
            if ($selectedOrigin === '') {
                @unlink($cookieFile);
                return ['http_code' => 200, 'status' => 'error', 'message' => "No matching starting point '{$from}' found for route {$route}"];
            }
        }

        $destHtml = fetchMtcEndpoint('getdestinationrouteorigin', [
            'csrf_test_name' => $csrfToken,
            'selroute' => $route,
            'selfrom' => $selectedOrigin,
            'selto' => ''
        ], $cookieFile);
        $destinations = parseMtcOptions($destHtml);
        if (empty($destinations)) {
            @unlink($cookieFile);
            return ['http_code' => 200, 'status' => 'error', 'message' => "No destinations found for route {$route} from {$selectedOrigin}"];
        }

        $selectedDest = '';
        if ($to === '') {
            $selectedDest = $destinations[0];
        } else {
            foreach ($destinations as $dest) {
                if (stripos($dest, $to) !== false || stripos($to, $dest) !== false) {
                    $selectedDest = $dest;
                    break;
                }
            }
            if ($selectedDest === '') {
                @unlink($cookieFile);
                return ['http_code' => 200, 'status' => 'error', 'message' => "No matching destination '{$to}' found for route {$route} from {$selectedOrigin}"];
            }
        }

        $timingHtml = fetchMtcEndpoint('ajaxbustimingsearch', [
            'csrf_test_name' => $csrfToken,
            'selroute' => $route,
            'selfrom' => $selectedOrigin,
            'selto' => $selectedDest
        ], $cookieFile);
        @unlink($cookieFile);

        $timings = parseMtcTimings($timingHtml);
        if (empty($timings)) {
            return ['http_code' => 200, 'status' => 'error', 'message' => "No scheduled departure times found for route {$route} from {$selectedOrigin} to {$selectedDest}"];
        }

        $payload = [
            'http_code' => 200,
            'status' => 'success',
            'route' => $route,
            'origin' => $selectedOrigin,
            'destination' => $selectedDest,
            'timings' => $timings,
            'cached_at' => date('Y-m-d H:i:s'),
            'source' => 'official_mtc_scheduled',
        ];
        if (is_dir($cacheDir) || @mkdir($cacheDir, 0775, true)) {
            @file_put_contents($cacheFile, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        return $payload;
    } catch (Throwable $e) {
        @unlink($cookieFile);
        if (function_exists('tc_log_server_error')) {
            tc_log_server_error('mtc-timing', $e->getMessage());
        } else {
            @error_log('[mtc-timing] ' . $e->getMessage());
        }
        if (is_file($cacheFile)) {
            $rawCache = file_get_contents($cacheFile);
            $decoded = is_string($rawCache) ? json_decode($rawCache, true) : null;
            if (is_array($decoded) && !empty($decoded['timings'])) {
                $decoded['http_code'] = 200;
                $decoded['stale_fallback'] = true;
                $decoded['error_code'] = 'MTC_UPSTREAM_UNAVAILABLE';
                $decoded['upstream_error'] = 'Upstream schedule service temporarily unavailable';
                return $decoded;
            }
        }
        return [
            'http_code' => 503,
            'status' => 'error',
            'error_code' => 'MTC_UPSTREAM_UNAVAILABLE',
            'message' => 'MTC live timing service is currently unreachable.'
        ];
    }
}

if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    header('Content-Type: application/json; charset=utf-8');

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Only GET requests are allowed'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $route = isset($_GET['route']) ? trim((string)$_GET['route']) : '';
    $from = isset($_GET['from']) ? trim((string)$_GET['from']) : '';
    $to = isset($_GET['to']) ? trim((string)$_GET['to']) : '';

    if ($route === '') {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => "Parameter 'route' is required"], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $res = get_mtc_timing_payload($route, $from, $to);
    $code = (int)($res['http_code'] ?? 200);
    unset($res['http_code']);
    http_response_code($code);
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
