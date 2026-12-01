<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config.php';
$conn->set_charset('utf8mb4');

// Include destination-aliases.php for resolveAliasMatch and safeNormalizeUnicode
if (file_exists(__DIR__ . '/destination-aliases.php')) {
    require_once __DIR__ . '/destination-aliases.php';
}

// Include local AI helper for synthesis
if (file_exists(__DIR__ . '/../local_ai.php')) {
    require_once __DIR__ . '/../local_ai.php';
} elseif (file_exists(__DIR__ . '/local_ai.php')) {
    require_once __DIR__ . '/local_ai.php';
}

/**
 * Calculates straight-line Haversine distance in kilometers between two coordinates.
 */
function haversine_km(float $lat1, float $lon1, float $lat2, float $lon2): float {
    $earthRadiusKm = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) * sin($dLat / 2) +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
         sin($dLon / 2) * sin($dLon / 2);
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return $earthRadiusKm * $c;
}

/**
 * Resolves a landmark/destination string to a verified row in `destinations`.
 */
function resolveDestinationLandmark(string $query, mysqli $conn): ?array {
    $normQuery = trim(function_exists('safeNormalizeUnicode') ? safeNormalizeUnicode($query) : $query);
    if ($normQuery === '') {
        return null;
    }

    // 1. Fetch aliases for resolveAliasMatch if available
    if (function_exists('resolveAliasMatch')) {
        $res = $conn->query("SELECT a.id, a.destination_id, d.name AS destination_name, a.alias, a.language
                             FROM destination_aliases a
                             JOIN destinations d ON a.destination_id = d.id
                             WHERE d.is_active = 1
                             ORDER BY CHAR_LENGTH(a.alias) DESC, a.id ASC");
        $aliases = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $aliases[] = $row;
            }
        }

        $match = resolveAliasMatch($normQuery, $aliases, $conn);
        if ($match !== null && isset($match['destination_id'])) {
            $stmt = $conn->prepare("SELECT id, name, city, category, latitude, longitude, overview, timings, entry_fee FROM destinations WHERE id = ? AND is_active = 1");
            $stmt->bind_param("i", $match['destination_id']);
            $stmt->execute();
            $dest = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($dest) {
                return $dest;
            }
        }
    }

    // 2. Direct name match or LIKE match in destinations
    $stmtLike = $conn->prepare("SELECT id, name, city, category, latitude, longitude, overview, timings, entry_fee FROM destinations WHERE is_active = 1 AND (LOWER(name) = LOWER(?) OR LOWER(name) LIKE CONCAT('%', LOWER(?), '%') OR LOWER(search_tags) LIKE CONCAT('%', LOWER(?), '%')) ORDER BY (LOWER(name) = LOWER(?)) DESC, CHAR_LENGTH(name) ASC LIMIT 1");
    $stmtLike->bind_param("ssss", $normQuery, $normQuery, $normQuery, $normQuery);
    $stmtLike->execute();
    $dest = $stmtLike->get_result()->fetch_assoc();
    $stmtLike->close();

    return $dest ?: null;
}

// Support both GET and POST
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$lat = null;
$lon = null;
$radiusKm = 15.0;
$limit = 3;
$categoryFilter = null;
$excludeId = null;
$originName = null;
$question = "What is near me?";

if ($method === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    if (is_array($body)) {
        if (isset($body['latitude'])) $rawLat = $body['latitude'];
        elseif (isset($body['lat'])) $rawLat = $body['lat'];

        if (isset($body['longitude'])) $rawLon = $body['longitude'];
        elseif (isset($body['lon'])) $rawLon = $body['lon'];

        if (isset($body['radius_km'])) $radiusKm = (float)$body['radius_km'];
        if (isset($body['limit'])) $limit = (int)$body['limit'];
        if (isset($body['category']) && trim((string)$body['category']) !== '') {
            $categoryFilter = trim((string)$body['category']);
        }
        if (isset($body['exclude_id'])) $excludeId = (int)$body['exclude_id'];
        if (isset($body['origin_name']) && trim((string)$body['origin_name']) !== '') {
            $originName = trim((string)$body['origin_name']);
        }
        if (isset($body['question']) && trim((string)$body['question']) !== '') {
            $question = trim((string)$body['question']);
        }
    }
} else {
    if (isset($_GET['lat'])) $rawLat = $_GET['lat'];
    elseif (isset($_GET['latitude'])) $rawLat = $_GET['latitude'];

    if (isset($_GET['lon'])) $rawLon = $_GET['lon'];
    elseif (isset($_GET['longitude'])) $rawLon = $_GET['longitude'];

    if (isset($_GET['radius_km'])) $radiusKm = (float)$_GET['radius_km'];
    if (isset($_GET['limit'])) $limit = (int)$_GET['limit'];
    if (isset($_GET['category']) && trim((string)$_GET['category']) !== '') {
        $categoryFilter = trim((string)$_GET['category']);
    }
    if (isset($_GET['exclude_id'])) $excludeId = (int)$_GET['exclude_id'];
    if (isset($_GET['origin_name']) && trim((string)$_GET['origin_name']) !== '') {
        $originName = trim((string)$_GET['origin_name']);
    }
    if (isset($_GET['q'])) $question = trim((string)$_GET['q']);
}

// 1. Determine origin: Landmark vs GPS
$isLandmarkRequested = false;
$destSearchQuery = null;
$originDestId = null;

if ($rawDestId !== null && trim((string)$rawDestId) !== '') {
    $isLandmarkRequested = true;
    $originDestId = (int)$rawDestId;
} elseif ($rawDest !== null && trim((string)$rawDest) !== '') {
    $isLandmarkRequested = true;
    $destSearchQuery = trim((string)$rawDest);
} elseif (($rawLat === null || $rawLon === null) && $rawQ !== null && trim((string)$rawQ) !== '') {
    // When no GPS coordinates are supplied, q acts as a destination search
    $isLandmarkRequested = true;
    $destSearchQuery = trim((string)$rawQ);
}

$originType = 'gps';
$originName = 'Current Location';
$originLat = null;
$originLon = null;

if ($isLandmarkRequested) {
    $originDest = null;
    if ($originDestId !== null) {
        $stmt = $conn->prepare("SELECT id, name, city, category, latitude, longitude, overview, timings, entry_fee FROM destinations WHERE id = ? AND is_active = 1");
        $stmt->bind_param("i", $originDestId);
        $stmt->execute();
        $originDest = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } elseif ($destSearchQuery !== null) {
        $originDest = resolveDestinationLandmark($destSearchQuery, $conn);
    }

    if (!$originDest) {
        http_response_code(404);
        $searchLabel = $destSearchQuery ?? (string)$originDestId;
        echo json_encode([
            "status" => "error",
            "success" => false,
            "error" => "destination_not_found",
            "message" => "I could not find a verified Chennai destination matching '{$searchLabel}'."
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $originType = 'destination';
    $originName = $originDest['name'];
    $originDestId = (int)$originDest['id'];
    $originLat = (float)$originDest['latitude'];
    $originLon = (float)$originDest['longitude'];
} else {
    // GPS Origin requested
    if ($rawLat === null || $rawLon === null || trim((string)$rawLat) === '' || trim((string)$rawLon) === '') {
        http_response_code(400);
        echo json_encode([
            "status" => "error",
            "success" => false,
            "error" => "missing_origin",
            "message" => "Either valid coordinates (lat, lon) or a destination origin must be provided."
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if (!is_numeric($rawLat) || !is_numeric($rawLon)) {
        http_response_code(400);
        echo json_encode([
            "status" => "error",
            "success" => false,
            "error" => "invalid_coordinates",
            "message" => "Valid latitude and longitude coordinates are required."
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $lat = (float)$rawLat;
    $lon = (float)$rawLon;

    if (is_nan($lat) || is_nan($lon) || is_infinite($lat) || is_infinite($lon) || $lat < -90.0 || $lat > 90.0 || $lon < -180.0 || $lon > 180.0) {
        http_response_code(400);
        echo json_encode([
            "status" => "error",
            "success" => false,
            "error" => "invalid_coordinates",
            "message" => "Coordinates out of bounds. Latitude must be in [-90, 90] and longitude in [-180, 180]."
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $originType = 'gps';
    $originName = 'Current Location';
    $originDestId = null;
    $originLat = $lat;
    $originLon = $lon;
}

$limit = max(1, min(10, $limit));

$limit = 3;
if ($rawLimit !== null && trim((string)$rawLimit) !== '' && is_numeric($rawLimit)) {
    $limit = max(1, min(10, (int)$rawLimit));
}

// 3. Category Filter
$categoryParam = trim((string)($rawCategory ?? ''));

// 4. Build Candidate Query
$sql = "SELECT id, name, city, category, latitude, longitude, overview, timings, entry_fee 
        FROM destinations 
        WHERE is_active = 1 
          AND latitude IS NOT NULL 
          AND longitude IS NOT NULL";

$params = [];
$types = "";

if ($originDestId !== null) {
    $sql .= " AND id != ?";
    $params[] = $originDestId;
    $types .= "i";
}

if ($categoryParam !== '') {
    $stmtCat = $conn->prepare("SELECT 1 FROM destinations WHERE is_active = 1 AND LOWER(category) = LOWER(?) LIMIT 1");
    $stmtCat->bind_param("s", $categoryParam);
    $stmtCat->execute();
    $catExactExists = $stmtCat->get_result()->num_rows > 0;
    $stmtCat->close();

    if ($catExactExists) {
        $sql .= " AND LOWER(category) = LOWER(?)";
        $params[] = $categoryParam;
        $types .= "s";
    } else {
        $sql .= " AND LOWER(category) LIKE CONCAT('%', LOWER(?), '%')";
        $params[] = $categoryParam;
        $types .= "s";
    }
}

$stmt = $conn->prepare($sql);
if (!$stmt) {
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Database query preparation failed."
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();

$allRows = [];
while ($row = $result->fetch_assoc()) {
    $destId = (int)$row['id'];
    // Self-exclusion: skip if ID matches exclude_id
    if ($excludeId !== null && $destId === $excludeId) {
        continue;
    }
    // Category filter check
    if ($categoryFilter !== null) {
        if (mb_stripos($row['category'], $categoryFilter) === false) {
            continue;
        }
    }
    $allRows[] = $row;
}
$stmt->close();

// Dynamic Radius Expansion: try 2km, 5km, 10km, 15km, 25km, 35km until results found
$radii = [max(0.5, $radiusKm), 5.0, 10.0, 15.0, 25.0, 35.0];
$nearbyList = [];
$activeRadius = $radiusKm;

foreach ($radii as $r) {
    $nearbyList = [];
    foreach ($allRows as $row) {
        $destLat = (float)$row['latitude'];
        $destLon = (float)$row['longitude'];
        $dist = haversine_km($lat, $lon, $destLat, $destLon);
        if ($dist <= $r) {
            $nearbyList[] = [
                "id" => (int)$row['id'],
                "name" => $row['name'],
                "city" => $row['city'],
                "category" => $row['category'],
                "latitude" => $destLat,
                "longitude" => $destLon,
                "distance_km" => round($dist, 1),
                "overview" => $row['overview'],
                "timings" => $row['timings']
            ];
        }
    }
    if (count($nearbyList) > 0 || $r >= 35.0) {
        $activeRadius = $r;
        break;
    }
}

// Sort by distance ascending
usort($candidates, fn($a, $b) => $a['distance_km'] <=> $b['distance_km'] ?: $a['id'] <=> $b['id']);

// 5. Dynamic Radius Expansion
$expansionSteps = [2.0, 5.0, 10.0, 15.0, 25.0, 35.0];
$finalRadius = 35.0;

if ($explicitRadius) {
    $finalRadius = $radiusKm;
} else {
    foreach ($expansionSteps as $step) {
        $countInStep = 0;
        foreach ($candidates as $c) {
            if ($c['distance_km'] <= $step) {
                $countInStep++;
            }
        }
        if ($countInStep >= $limit) {
            $finalRadius = $step;
            break;
        }
    }
}

$filtered = [];
foreach ($candidates as $c) {
    if ($c['distance_km'] <= $finalRadius) {
        $filtered[] = $c;
    }
}

$topDestinations = array_slice($filtered, 0, $limit);
$foundCount = count($topDestinations);

// 3. No destinations found within radius
if ($foundCount === 0) {
    $originLabel = $originName !== null ? $originName : "your current location";
    $catLabel = $categoryFilter !== null ? " " . strtolower($categoryFilter) . "s" : " tourist attractions";
    $unavailableMsg = "No verified Chennai{$catLabel} were found near {$originLabel} (searched within " . round($activeRadius) . " km).";
    echo json_encode([
        "status" => "ok",
        "success" => true,
        "count" => 0,
        "user_coords" => ["latitude" => $lat, "longitude" => $lon],
        "radius_km" => $activeRadius,
        "destinations" => [],
        "results" => [],
        "topic" => "Nearby Attractions",
        "answer" => $unavailableMsg,
        "ai_generated" => false
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// 4. Construct compact verified facts
$factLines = [];
$fallbackLines = [];
$originLabel = $originName !== null ? $originName : "you";

foreach ($topDestinations as $i => $d) {
    $num = $i + 1;
    $distStr = number_format($d['distance_km'], 1, '.', '');
    $factLines[] = "{$num}. {$d['name']} (about {$distStr} km from {$originLabel}). Category: {$d['category']}. Overview: {$d['overview']}";
    $fallbackLines[] = "{$d['name']} is about {$distStr} km away";
}

$verifiedFacts = "Nearest Verified Attractions:\n" . implode("\n", $factLines) .
    "\n\nINSTRUCTIONS: State the nearest attraction and its verified distance in km from {$originLabel}.";
$deterministicAnswer = "The nearest attraction to {$originLabel} is " . $fallbackLines[0] . "." .
    (count($fallbackLines) > 1 ? " Also nearby: " . $fallbackLines[1] . "." : "");

// 8. Natural-language synthesis with local Gemma (if available)
$finalAnswer = $deterministicAnswer;
$isAi = false;

if (function_exists('call_local_gemma')) {
    $gemmaTopic = "Nearby Attractions";
    $verifiedFacts = "Nearest Verified Attractions " . ($categoryParam !== '' ? "in category '{$categoryParam}' " : "") . "{$fromPhrase}:\n" . implode("\n", $factLines) .
        "\n\nINSTRUCTIONS: State the nearest attraction and its verified distance in km {$fromPhrase}.";
    $aiAnswer = call_local_gemma($question, $gemmaTopic, $verifiedFacts, [
        'timeout' => 12
    ]);

    if ($aiAnswer !== null && trim($aiAnswer) !== '') {
        $finalAnswer = trim($aiAnswer);
        $isAi = true;
    }
}

// 9. Return standard JSON contract
echo json_encode([
    "status" => "ok",
    "success" => true,
    "count" => $foundCount,
    "user_coords" => ["latitude" => $lat, "longitude" => $lon],
    "radius_km" => $activeRadius,
    "destinations" => $topDestinations,
    "results" => $topDestinations,
    "topic" => "Nearby Attractions",
    "answer" => $finalAnswer,
    "ai_generated" => $isAi
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
