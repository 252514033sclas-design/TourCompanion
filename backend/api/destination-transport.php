<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/destination-aliases.php';

// Method validation: only GET requests are allowed
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode([
        "status" => "error",
        "message" => "Only GET requests are allowed"
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Calculates straight-line Haversine distance in meters between two coordinates.
 */
function haversine_distance_meters(float $lat1, float $lon1, float $lat2, float $lon2): int {
    $earthRadiusM = 6371000.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2.0) * sin($dLat / 2.0) +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
         sin($dLon / 2.0) * sin($dLon / 2.0);
    $c = 2.0 * atan2(sqrt($a), sqrt(1.0 - $a));
    return (int)round($earthRadiusM * $c);
}

/**
 * Reusable function to fetch verified nearby transport stops for a destination record.
 * Generic for all categories: beaches, temples, museums, malls, heritage sites, zoos, etc.
 *
 * @param mysqli $conn Active database connection
 * @param int $destinationId Destination ID from destinations table
 * @param float $maxBusDistM Maximum radius for bus stops in meters (default 2500m)
 * @param float $maxMetroDistM Maximum radius for metro stations in meters (default 3000m)
 * @param int $limitBus Maximum distinct bus stops to return (default 5)
 * @param int $limitMetro Maximum distinct metro stations to return (default 3)
 * @return array|null Structured transport mapping data or null if destination not found
 */
function getDestinationTransportStops(
    mysqli $conn,
    int $destinationId,
    float $maxBusDistM = 2500.0,
    float $maxMetroDistM = 3000.0,
    int $limitBus = 5,
    int $limitMetro = 3
): ?array {
    // 1. Fetch destination details
    $stmt = $conn->prepare("SELECT id, name, category, city, latitude, longitude, nearest_bus_stop, nearest_metro 
                            FROM destinations 
                            WHERE id = ? AND is_active = 1 AND listing_status = 'active'");
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param("i", $destinationId);
    $stmt->execute();
    $dest = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$dest || $dest['latitude'] === null || $dest['longitude'] === null) {
        return null;
    }

    $destLat = (float)$dest['latitude'];
    $destLon = (float)$dest['longitude'];

    if ($destLat < -90.0 || $destLat > 90.0 || $destLon < -180.0 || $destLon > 180.0 || ($destLat == 0.0 && $destLon == 0.0)) {
        return null;
    }

    // 2. Compute bounding box for spatial index lookup
    $searchRadiusM = max($maxBusDistM, $maxMetroDistM, 3500.0);
    $latDelta = $searchRadiusM / 111045.0;
    $cosLat = cos(deg2rad($destLat));
    $lonDelta = $searchRadiusM / (111045.0 * max(abs($cosLat), 0.001));

    $minLat = $destLat - $latDelta;
    $maxLat = $destLat + $latDelta;
    $minLon = $destLon - $lonDelta;
    $maxLon = $destLon + $lonDelta;

    // Utilize existing idx_stops_lat_lon (stop_lat, stop_lon)
    $stmt = $conn->prepare("SELECT stop_id, stop_name, stop_lat, stop_lon, parent_station
                            FROM transport_stops
                            WHERE stop_lat BETWEEN ? AND ?
                              AND stop_lon BETWEEN ? AND ?");
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param("dddd", $minLat, $maxLat, $minLon, $maxLon);
    $stmt->execute();
    $candidates = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $busCandidates = [];
    $metroCandidates = [];

    foreach ($candidates as $cand) {
        $sLat = (float)$cand['stop_lat'];
        $sLon = (float)$cand['stop_lon'];
        $dist = haversine_distance_meters($destLat, $destLon, $sLat, $sLon);

        $stopData = [
            'stop_id' => (string)$cand['stop_id'],
            'stop_name' => (string)$cand['stop_name'],
            'distance_m' => $dist,
            'latitude' => $sLat,
            'longitude' => $sLon,
            'parent_station' => $cand['parent_station'] !== null && $cand['parent_station'] !== '' ? (string)$cand['parent_station'] : null
        ];

        if (str_starts_with($cand['stop_id'], 'MTC-')) {
            if ($dist <= $maxBusDistM) {
                $busCandidates[] = $stopData;
            }
        } elseif (str_starts_with($cand['stop_id'], 'CMRL-')) {
            if ($dist <= $maxMetroDistM) {
                $metroCandidates[] = $stopData;
            }
        }
    }

    // Fallback: If no bus stop within search radius, query nearest MTC stop in DB
    if (empty($busCandidates)) {
        $stmtFb = $conn->prepare("SELECT stop_id, stop_name, stop_lat, stop_lon, parent_station
                                  FROM transport_stops
                                  WHERE stop_id LIKE 'MTC-%'
                                  ORDER BY ABS(stop_lat - ?) + ABS(stop_lon - ?) ASC
                                  LIMIT 3");
        if ($stmtFb) {
            $stmtFb->bind_param("dd", $destLat, $destLon);
            $stmtFb->execute();
            $fbRows = $stmtFb->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmtFb->close();
            foreach ($fbRows as $cand) {
                $sLat = (float)$cand['stop_lat'];
                $sLon = (float)$cand['stop_lon'];
                $dist = haversine_distance_meters($destLat, $destLon, $sLat, $sLon);
                $busCandidates[] = [
                    'stop_id' => (string)$cand['stop_id'],
                    'stop_name' => (string)$cand['stop_name'],
                    'distance_m' => $dist,
                    'latitude' => $sLat,
                    'longitude' => $sLon,
                    'parent_station' => null
                ];
            }
        }
    }

    // Sort strictly by distance ascending
    usort($busCandidates, fn($a, $b) => $a['distance_m'] <=> $b['distance_m']);
    usort($metroCandidates, fn($a, $b) => $a['distance_m'] <=> $b['distance_m']);

    // Deduplicate bus stops by normalized stop name to avoid duplicate opposite-direction platforms
    $distinctBus = [];
    $seenBusNames = [];
    foreach ($busCandidates as $bs) {
        $normName = strtolower(trim($bs['stop_name']));
        if (!isset($seenBusNames[$normName])) {
            $seenBusNames[$normName] = true;
            $distinctBus[] = $bs;
            if (count($distinctBus) >= $limitBus) {
                break;
            }
        }
    }

    // Deduplicate metro platforms by parent station / base station name
    $distinctMetro = [];
    $seenMetroStations = [];
    foreach ($metroCandidates as $ms) {
        $parent = $ms['parent_station'] ?? $ms['stop_id'];
        $baseName = strtoupper(trim(preg_replace('/(\s+METRO|\s+STATION).*/i', '', $ms['stop_name'])));
        $key = $parent ?: $baseName;
        if (!isset($seenMetroStations[$key])) {
            $seenMetroStations[$key] = true;
            $distinctMetro[] = $ms;
            if (count($distinctMetro) >= $limitMetro) {
                break;
            }
        }
    }

    $nearestBus = !empty($distinctBus) ? [
        'stop_id' => $distinctBus[0]['stop_id'],
        'stop_name' => $distinctBus[0]['stop_name'],
        'distance_m' => $distinctBus[0]['distance_m']
    ] : null;

    $nearestMetro = !empty($distinctMetro) ? [
        'stop_id' => $distinctMetro[0]['stop_id'],
        'stop_name' => $distinctMetro[0]['stop_name'],
        'distance_m' => $distinctMetro[0]['distance_m']
    ] : null;

    return [
        'destination_id' => (int)$dest['id'],
        'destination' => (string)$dest['name'],
        'category' => (string)$dest['category'],
        'coordinates' => [
            'latitude' => $destLat,
            'longitude' => $destLon
        ],
        'transport' => [
            'bus' => $distinctBus,
            'metro' => $distinctMetro
        ],
        'summary' => [
            'nearest_bus_stop' => $nearestBus,
            'nearest_metro_station' => $nearestMetro
        ]
    ];
}

// ---------------------------------------------------------------------
// HTTP Request Handling
// ---------------------------------------------------------------------
try {
    $destinationId = null;

    if (isset($_GET['destination_id']) && trim((string)$_GET['destination_id']) !== '') {
        $rawId = trim((string)$_GET['destination_id']);
        if (!ctype_digit($rawId)) {
            http_response_code(400);
            echo json_encode([
                "status" => "error",
                "message" => "Parameter 'destination_id' must be a positive integer"
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        $destinationId = (int)$rawId;
    }

    // If destination_id not provided, try resolving from query string 'q' or 'destination'
    if ($destinationId === null) {
        $qParam = isset($_GET['q']) ? trim((string)$_GET['q']) : (isset($_GET['destination']) ? trim((string)$_GET['destination']) : '');
        if ($qParam !== '') {
            // Check destination aliases first
            $sqlAliases = "SELECT a.id, a.destination_id, d.name AS destination_name, a.alias, a.language
                           FROM destination_aliases a
                           JOIN destinations d ON a.destination_id = d.id
                           WHERE d.is_active = 1 AND d.listing_status = 'active'
                           ORDER BY CHAR_LENGTH(a.alias) DESC, a.id ASC";
            $resAliases = $conn->query($sqlAliases);
            $aliasList = [];
            if ($resAliases) {
                while ($arow = $resAliases->fetch_assoc()) {
                    $aliasList[] = [
                        "id" => (int)$arow['id'],
                        "destination_id" => (int)$arow['destination_id'],
                        "destination_name" => $arow['destination_name'],
                        "alias" => $arow['alias'],
                        "language" => $arow['language']
                    ];
                }
            }

            $aliasMatch = resolveAliasMatch($qParam, $aliasList, $conn);
            if ($aliasMatch !== null) {
                $destinationId = (int)$aliasMatch['destination_id'];
            } else {
                // Direct destination name match
                $stmtName = $conn->prepare("SELECT id FROM destinations WHERE LOWER(name) = LOWER(?) AND is_active = 1 AND listing_status = 'active' LIMIT 1");
                if ($stmtName) {
                    $stmtName->bind_param("s", $qParam);
                    $stmtName->execute();
                    $nameRow = $stmtName->get_result()->fetch_assoc();
                    $stmtName->close();
                    if ($nameRow) {
                        $destinationId = (int)$nameRow['id'];
                    }
                }
            }
        }
    }

    if ($destinationId === null) {
        http_response_code(400);
        echo json_encode([
            "status" => "error",
            "message" => "Either 'destination_id' or 'q' parameter is required"
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // Custom radii if provided
    $busRadius = isset($_GET['bus_radius_m']) && is_numeric($_GET['bus_radius_m']) ? (float)$_GET['bus_radius_m'] : 2500.0;
    $metroRadius = isset($_GET['metro_radius_m']) && is_numeric($_GET['metro_radius_m']) ? (float)$_GET['metro_radius_m'] : 3000.0;

    $data = getDestinationTransportStops($conn, $destinationId, $busRadius, $metroRadius);

    if ($data === null) {
        http_response_code(404);
        echo json_encode([
            "status" => "error",
            "message" => "Destination ID {$destinationId} not found or has no valid coordinates"
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    echo json_encode(array_merge(["status" => "success"], $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
    tc_log_server_error('destination-transport', $e->getMessage());
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "error_code" => "TRANSPORT_INTERNAL_ERROR",
        "message" => "Internal server error"
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
