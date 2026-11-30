<?php
/**
 * MTC (Metropolitan Transport Corporation) Dynamic Extraction Proof-of-Concept (PoC)
 * 
 * Tests request-time dynamic data extraction from official MTC website (mtcbus.tn.gov.in).
 * Analyzes session/cookie handling, CSRF token mechanics, endpoint formats,
 * dynamic route substitution (66, 5C, 21G), timing structure, and failure modes.
 */
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$cookieFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mtc_cookies_' . uniqid() . '.txt';

function makeRequest(string $url, string $cookieFile, array $options = []): array {
    $ch = curl_init($url);
    $defaultHeaders = [
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
        'Accept-Language: en-US,en;q=0.9',
        'Connection: keep-alive',
    ];

    $headers = array_merge($defaultHeaders, $options['headers'] ?? []);

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, $options['timeout'] ?? 15);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_HEADER, true);

    if (isset($options['post'])) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $options['post']);
    }

    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $info = curl_getinfo($ch);

    $headerSize = $info['header_size'] ?? 0;
    $rawHeaders = substr($raw ?: '', 0, $headerSize);
    $body = substr($raw ?: '', $headerSize);

    curl_close($ch);

    return [
        'url' => $url,
        'effective_url' => $info['url'] ?? $url,
        'http_code' => $info['http_code'] ?? 0,
        'content_type' => $info['content_type'] ?? '',
        'redirect_count' => $info['redirect_count'] ?? 0,
        'error' => $err,
        'headers' => $rawHeaders,
        'body' => $body,
        'size' => strlen($body)
    ];
}

function parseCookieJar(string $cookieFile): array {
    if (!file_exists($cookieFile)) return [];
    $lines = file($cookieFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $cookies = [];
    foreach ($lines as $line) {
        if (str_starts_with($line, '#')) continue;
        $parts = preg_split('/\t+/', $line);
        if (count($parts) >= 7) {
            $cookies[$parts[5]] = $parts[6];
        }
    }
    return $cookies;
}

function extractCsrfToken(string $html, array $cookies): ?string {
    // 1. Check cookies for csrf cookie
    if (isset($cookies['csrf_cookie_name'])) {
        return $cookies['csrf_cookie_name'];
    }
    foreach ($cookies as $name => $val) {
        if (stripos($name, 'csrf') !== false) {
            return $val;
        }
    }

    // 2. Check input fields
    if (preg_match('/name=["\'](?:csrf_test_name|csrf_token|csrf)["\']\s+value=["\']([a-f0-9]+)["\']/i', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/value=["\']([a-f0-9]{32,})["\']\s+name=["\'](?:csrf_test_name|csrf_token|csrf)["\']/i', $html, $m)) {
        return $m[1];
    }

    // 3. Check JS variables
    if (preg_match('/csrf_test_name\s*[:=]\s*["\']([a-f0-9]{32,})["\']/i', $html, $m)) {
        return $m[1];
    }

    return null;
}

function parseOptionValues(string $html): array {
    $values = [];
    if (preg_match_all('/<option[^>]*value=["\']([^"\']*)["\'][^>]*>(.*?)<\/option>/is', $html, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $val = trim($m[1]);
            $text = trim(strip_tags($m[2]));
            if ($val !== '' && $val !== '0' && stripos($text, 'select') === false) {
                $values[$val] = $text;
            }
        }
    }
    return $values;
}

echo "====================================================================\n";
echo "MTC DYNAMIC EXTRACTION PROOF-OF-CONCEPT (PoC) REPORT\n";
echo "Timestamp: " . date('Y-m-d H:i:s') . "\n";
echo "====================================================================\n\n";

// -------------------------------------------------------------
// Section A: Initial MTC page test
// -------------------------------------------------------------
echo "### SECTION A: INITIAL MTC PAGE TEST\n";
$initUrl = "https://mtcbus.tn.gov.in/";
echo "Testing initial page: $initUrl\n";
$initRes = makeRequest($initUrl, $cookieFile);

echo "HTTP Status: " . $initRes['http_code'] . "\n";
echo "Effective URL: " . $initRes['effective_url'] . "\n";
echo "Content-Type: " . $initRes['content_type'] . "\n";
echo "Redirect Count: " . $initRes['redirect_count'] . "\n";
echo "Response Size: " . $initRes['size'] . " bytes\n";
if ($initRes['error']) {
    echo "cURL Error: " . $initRes['error'] . "\n";
}

$cookies = parseCookieJar($cookieFile);
echo "Cookies Captured: " . json_encode($cookies) . "\n";

$csrfToken = extractCsrfToken($initRes['body'], $cookies);
echo "CSRF Token Extracted: " . ($csrfToken ? $csrfToken : "NONE DETECTED") . "\n";

// Also test if there is a specific bustiming page
$timingPageUrl = "https://mtcbus.tn.gov.in/Home/bustiming";
echo "\nTesting timing form page: $timingPageUrl\n";
$timingPageRes = makeRequest($timingPageUrl, $cookieFile);
echo "HTTP Status: " . $timingPageRes['http_code'] . "\n";
echo "Response Size: " . $timingPageRes['size'] . " bytes\n";
$cookiesTiming = parseCookieJar($cookieFile);
$csrfTokenTiming = extractCsrfToken($timingPageRes['body'], $cookiesTiming);
if ($csrfTokenTiming) {
    $csrfToken = $csrfTokenTiming;
    echo "CSRF Token from bustiming page: $csrfToken\n";
}
echo "\n";

// Sample CSRF from prompt for comparison
$sampleCsrf = "e73694286fed3a82b5b7c8d0173c5e4f";

// -------------------------------------------------------------
// Test Routes: 66, 5C, 21G
// -------------------------------------------------------------
$routesToTest = ['66', '5C', '21G'];
$routeResults = [];

foreach ($routesToTest as $route) {
    echo "--------------------------------------------------------------------\n";
    echo "### TESTING ROUTE: $route\n";
    echo "--------------------------------------------------------------------\n";

    // 1. Origin endpoint
    $tokenToUse = $csrfToken ?: $sampleCsrf;
    $originUrl = "https://mtcbus.tn.gov.in/Home/getoriginbyroute?csrf_test_name=" . urlencode($tokenToUse) . "&selroute=" . urlencode($route) . "&selfrom=&selto=";
    echo "1. Calling Origin Endpoint:\n$originUrl\n";
    $originRes = makeRequest($originUrl, $cookieFile, [
        'headers' => [
            'X-Requested-With: XMLHttpRequest',
            'Referer: https://mtcbus.tn.gov.in/'
        ]
    ]);

    echo "HTTP Status: " . $originRes['http_code'] . "\n";
    echo "Content-Type: " . $originRes['content_type'] . "\n";
    echo "Size: " . $originRes['size'] . " bytes\n";
    $originBodySample = substr(trim($originRes['body']), 0, 300);
    echo "Body sample: " . $originBodySample . "\n";

    $origins = parseOptionValues($originRes['body']);
    if (empty($origins) && !empty($originRes['body'])) {
        // Test if JSON
        $json = json_decode($originRes['body'], true);
        if ($json) {
            echo "Format: JSON\n";
            $origins = $json;
        } else {
            echo "Format: HTML / text fragment\n";
        }
    } else {
        echo "Format: HTML <option> elements (" . count($origins) . " parsed)\n";
    }

    echo "Discovered Origins: " . json_encode(array_slice($origins, 0, 5, true)) . "\n";

    $selectedOrigin = null;
    if (!empty($origins)) {
        // pick first key or value
        $selectedOrigin = array_key_first($origins);
    }

    // 2. Destination endpoint
    $destinations = [];
    $selectedDest = null;
    if ($selectedOrigin !== null) {
        $destUrl = "https://mtcbus.tn.gov.in/Home/getdestinationrouteorigin?csrf_test_name=" . urlencode($tokenToUse) . "&selroute=" . urlencode($route) . "&selfrom=" . urlencode((string)$selectedOrigin) . "&selto=";
        echo "\n2. Calling Destination Endpoint with origin '$selectedOrigin':\n$destUrl\n";
        $destRes = makeRequest($destUrl, $cookieFile, [
            'headers' => [
                'X-Requested-With: XMLHttpRequest',
                'Referer: https://mtcbus.tn.gov.in/'
            ]
        ]);

        echo "HTTP Status: " . $destRes['http_code'] . "\n";
        echo "Content-Type: " . $destRes['content_type'] . "\n";
        echo "Size: " . $destRes['size'] . " bytes\n";
        echo "Body sample: " . substr(trim($destRes['body']), 0, 300) . "\n";

        $destinations = parseOptionValues($destRes['body']);
        if (empty($destinations) && !empty($destRes['body'])) {
            $json = json_decode($destRes['body'], true);
            if ($json) $destinations = $json;
        }
        echo "Discovered Destinations (" . count($destinations) . "): " . json_encode(array_slice($destinations, 0, 5, true)) . "\n";

        if (!empty($destinations)) {
            $selectedDest = array_key_first($destinations);
        }
    } else {
        echo "\n2. Skipping Destination Endpoint (no origins returned)\n";
    }

    // 3. Timing endpoint
    $timingRes = null;
    if ($selectedOrigin !== null && $selectedDest !== null) {
        $timingUrl = "https://mtcbus.tn.gov.in/Home/ajaxbustimingsearch?csrf_test_name=" . urlencode($tokenToUse) . "&selroute=" . urlencode($route) . "&selfrom=" . urlencode((string)$selectedOrigin) . "&selto=" . urlencode((string)$selectedDest);
        echo "\n3. Calling Timing Endpoint ($selectedOrigin -> $selectedDest):\n$timingUrl\n";
        $timingRes = makeRequest($timingUrl, $cookieFile, [
            'headers' => [
                'X-Requested-With: XMLHttpRequest',
                'Referer: https://mtcbus.tn.gov.in/'
            ]
        ]);

        echo "HTTP Status: " . $timingRes['http_code'] . "\n";
        echo "Content-Type: " . $timingRes['content_type'] . "\n";
        echo "Size: " . $timingRes['size'] . " bytes\n";
        echo "Body sample: " . substr(trim($timingRes['body']), 0, 500) . "\n";

        // Check if timing table or list exists in body
        if (stripos($timingRes['body'], '<table') !== false) {
            echo "Timing contains <table> element.\n";
            // extract table headers or sample rows
            if (preg_match_all('/<th[^>]*>(.*?)<\/th>/is', $timingRes['body'], $thMatches)) {
                echo "Table Headers: " . json_encode(array_map('trim', array_map('strip_tags', $thMatches[1]))) . "\n";
            }
            if (preg_match_all('/<tr[^>]*>(.*?)<\/tr>/is', $timingRes['body'], $trMatches)) {
                echo "Total Rows in Timing Table: " . count($trMatches[0]) . "\n";
                if (isset($trMatches[0][1])) {
                    echo "First Data Row: " . trim(strip_tags(str_replace('</td>', ' | ', $trMatches[0][1]))) . "\n";
                }
            }
        }
    } else {
        echo "\n3. Skipping Timing Endpoint (missing origin or destination)\n";
    }

    $routeResults[$route] = [
        'origin_count' => count($origins),
        'dest_count' => count($destinations),
        'has_timing' => ($timingRes && $timingRes['http_code'] === 200 && $timingRes['size'] > 50)
    ];
    echo "\n";
}

// -------------------------------------------------------------
// Section: CSRF & Session Tests
// -------------------------------------------------------------
echo "====================================================================\n";
echo "### CSRF / SESSION SPECIFIC TESTS\n";
echo "====================================================================\n";

// Test A: Can sample CSRF be used WITHOUT cookies?
$emptyCookie = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'empty_cookie_' . uniqid() . '.txt';
$testSampleWithoutCookie = makeRequest("https://mtcbus.tn.gov.in/Home/getoriginbyroute?csrf_test_name=$sampleCsrf&selroute=66&selfrom=&selto=", $emptyCookie);
echo "A. Request with sample CSRF and NO cookies: HTTP " . $testSampleWithoutCookie['http_code'] . ", size: " . $testSampleWithoutCookie['size'] . "\n";
echo "Body: " . substr(trim($testSampleWithoutCookie['body']), 0, 150) . "\n";

// Test B: Can request with WRONG/MISSING csrf work?
$testMissingCsrf = makeRequest("https://mtcbus.tn.gov.in/Home/getoriginbyroute?selroute=66&selfrom=&selto=", $cookieFile);
echo "B. Request with MISSING csrf_test_name: HTTP " . $testMissingCsrf['http_code'] . ", size: " . $testMissingCsrf['size'] . "\n";
echo "Body: " . substr(trim($testMissingCsrf['body']), 0, 150) . "\n";

$testBogusCsrf = makeRequest("https://mtcbus.tn.gov.in/Home/getoriginbyroute?csrf_test_name=bogus1234567890abcdef1234567890ab&selroute=66&selfrom=&selto=", $cookieFile);
echo "C. Request with BOGUS csrf_test_name: HTTP " . $testBogusCsrf['http_code'] . ", size: " . $testBogusCsrf['size'] . "\n";
echo "Body: " . substr(trim($testBogusCsrf['body']), 0, 150) . "\n";

// -------------------------------------------------------------
// Section: Failure Testing
// -------------------------------------------------------------
echo "\n====================================================================\n";
echo "### FAILURE MODE TESTS\n";
echo "====================================================================\n";

$tokenToUse = $csrfToken ?: $sampleCsrf;

// 1. Invalid route
$invalidRouteUrl = "https://mtcbus.tn.gov.in/Home/getoriginbyroute?csrf_test_name=" . urlencode($tokenToUse) . "&selroute=DOES_NOT_EXIST&selfrom=&selto=";
$resInvRoute = makeRequest($invalidRouteUrl, $cookieFile);
echo "1. Invalid Route ('DOES_NOT_EXIST'): HTTP " . $resInvRoute['http_code'] . ", size: " . $resInvRoute['size'] . "\n";
echo "Body: " . substr(trim($resInvRoute['body']), 0, 150) . "\n";

// 2. Missing origin in timing search
$missingOriginUrl = "https://mtcbus.tn.gov.in/Home/ajaxbustimingsearch?csrf_test_name=" . urlencode($tokenToUse) . "&selroute=66&selfrom=&selto=TAMBARAM+WEST";
$resMissOrigin = makeRequest($missingOriginUrl, $cookieFile);
echo "2. Missing Origin in Timing Search: HTTP " . $resMissOrigin['http_code'] . ", size: " . $resMissOrigin['size'] . "\n";
echo "Body: " . substr(trim($resMissOrigin['body']), 0, 150) . "\n";

// 3. Invalid origin in destination search
$invalidOriginUrl = "https://mtcbus.tn.gov.in/Home/getdestinationrouteorigin?csrf_test_name=" . urlencode($tokenToUse) . "&selroute=66&selfrom=INVALID_ORIGIN_XYZ&selto=";
$resInvOrigin = makeRequest($invalidOriginUrl, $cookieFile);
echo "3. Invalid Origin in Destination Search: HTTP " . $resInvOrigin['http_code'] . ", size: " . $resInvOrigin['size'] . "\n";
echo "Body: " . substr(trim($resInvOrigin['body']), 0, 150) . "\n";

// 4. Invalid destination in timing search
$invalidDestUrl = "https://mtcbus.tn.gov.in/Home/ajaxbustimingsearch?csrf_test_name=" . urlencode($tokenToUse) . "&selroute=66&selfrom=POONAMALLEE&selto=INVALID_DEST_XYZ";
$resInvDest = makeRequest($invalidDestUrl, $cookieFile);
echo "4. Invalid Destination in Timing Search: HTTP " . $resInvDest['http_code'] . ", size: " . $resInvDest['size'] . "\n";
echo "Body: " . substr(trim($resInvDest['body']), 0, 150) . "\n";

// 5. Connection failure simulation
$connFailUrl = "https://invalid-mtc-host-test-999.gov.in/Home/getoriginbyroute";
$resConnFail = makeRequest($connFailUrl, $cookieFile, ['timeout' => 3]);
echo "5. Simulated Connection Failure: HTTP " . $resConnFail['http_code'] . ", error: " . $resConnFail['error'] . "\n";

// -------------------------------------------------------------
// Section: Static Database Comparison
// -------------------------------------------------------------
echo "\n====================================================================\n";
echo "### STATIC TRANSPORT DB COMPARISON\n";
echo "====================================================================\n";

require_once __DIR__ . '/config.php';

$checkRoutes = ['66', '5C', '21G'];
foreach ($checkRoutes as $r) {
    $stmt = $conn->prepare("SELECT route_id, route_short_name, route_long_name, route_type FROM transport_routes WHERE LOWER(route_short_name) = LOWER(?) OR LOWER(route_id) = LOWER(?) LIMIT 5");
    $stmt->bind_param("ss", $r, $r);
    $stmt->execute();
    $dbRes = $stmt->get_result();
    $rows = [];
    while ($row = $dbRes->fetch_assoc()) {
        $rows[] = $row;
    }
    $stmt->close();

    echo "Static DB Route '$r': " . count($rows) . " match(es) found\n";
    foreach ($rows as $row) {
        echo "  - ID: {$row['route_id']}, Short: {$row['route_short_name']}, Long: {$row['route_long_name']}\n";
    }
    if (empty($rows)) {
        // Check partial match
        $likePattern = "%$r%";
        $stmtLike = $conn->prepare("SELECT route_id, route_short_name, route_long_name FROM transport_routes WHERE route_short_name LIKE ? OR route_long_name LIKE ? LIMIT 3");
        $stmtLike->bind_param("ss", $likePattern, $likePattern);
        $stmtLike->execute();
        $likeRes = $stmtLike->get_result();
        while ($lRow = $likeRes->fetch_assoc()) {
            echo "  (Partial candidate): ID: {$lRow['route_id']}, Short: {$lRow['route_short_name']}, Long: {$lRow['route_long_name']}\n";
        }
        $stmtLike->close();
    }
}

// Cleanup temporary cookies
@unlink($cookieFile);
@unlink($emptyCookie);
echo "\nPoC complete.\n";

