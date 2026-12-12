<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers/StopNameFormatter.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode([
        "status" => "error",
        "message" => "Only GET requests are allowed"
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $city = isset($_GET['city']) ? trim((string)$_GET['city']) : '';
    $category = isset($_GET['category']) ? trim((string)$_GET['category']) : '';
    $q = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
    $level = isset($_GET['verification_level']) ? trim((string)$_GET['verification_level']) : '';
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 0;
    $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;

    if ($limit < 0) $limit = 0;
    if ($limit > 250) $limit = 250;

    // Fetch live tier counts (public counts include ONLY active/approved rows)
    $counts = ['total' => 0, 'verified' => 0, 'collected' => 0, 'hidden' => 0];
    $cRes = $conn->query("SELECT verification_level, listing_status, COUNT(*) AS cnt FROM destinations GROUP BY verification_level, listing_status");
    if ($cRes) {
        while ($cr = $cRes->fetch_assoc()) {
            $n = (int)$cr['cnt'];
            if (($cr['listing_status'] ?? 'active') !== 'active') {
                $counts['hidden'] += $n;
                continue;
            }
            $counts['total'] += $n;
            if (($cr['verification_level'] ?? '') === 'collected') {
                $counts['collected'] += $n;
            } else {
                $counts['verified'] += $n;
            }
        }
    }

    // Load computed nearby malls map (strictly active/approved malls only)
    $mallsMap = [];
    $mRes = $conn->query(
        "SELECT m.destination_id, m.mall_destination_id, m.mall_name, m.distance_km, m.rank_order
         FROM destination_nearby_malls m
         JOIN destinations dm ON dm.id = m.mall_destination_id AND dm.is_active = 1 AND dm.listing_status = 'active'
         ORDER BY m.destination_id, m.rank_order"
    );
    if ($mRes) {
        while ($mr = $mRes->fetch_assoc()) {
            $did = (int)$mr['destination_id'];
            $mallsMap[$did][] = [
                'mall_destination_id' => (int)$mr['mall_destination_id'],
                'name' => (string)$mr['mall_name'],
                'distance_km' => (float)$mr['distance_km'],
                'distance_label' => sprintf('~%.2f km (straight-line)', (float)$mr['distance_km']),
            ];
        }
    }

    $baseConditions = ["d.is_active = 1", "d.listing_status = 'active'"];
    $baseParams = [];
    $baseTypes = '';

    if ($city !== '') {
        $baseConditions[] = "LOWER(d.city) = LOWER(?)";
        $baseParams[] = $city;
        $baseTypes .= 's';
    }
    if ($category !== '') {
        $baseConditions[] = "d.category LIKE ?";
        $baseParams[] = '%' . $category . '%';
        $baseTypes .= 's';
    }
    if ($level === 'verified' || $level === 'collected') {
        $baseConditions[] = "d.verification_level = ?";
        $baseParams[] = $level;
        $baseTypes .= 's';
    }

    $selectCols = "d.id, d.name, d.name_ta, d.name_hi, d.city, d.district, d.area, d.category,
                   d.latitude, d.longitude, d.search_tags, d.overview, d.timings, d.entry_fee,
                   d.how_to_reach, d.nearest_metro, d.nearest_bus_stop, d.best_time_to_visit,
                   d.things_to_do, d.safety_tips, d.nearby_attractions, d.source_url, d.verified_on,
                   d.is_active, d.verification_level, d.timings_status, d.entry_fee_status,
                   d.overview_source, d.overview_licence";

    $limitSql = '';
    if ($limit > 0) {
        $limitSql = " LIMIT {$limit} OFFSET {$offset}";
    }

    if ($q === '') {
        $whereClause = implode(" AND ", $baseConditions);
        $sql = "SELECT {$selectCols} FROM destinations d WHERE {$whereClause} ORDER BY (d.verification_level = 'verified') DESC, d.name ASC{$limitSql}";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new Exception("prepare_failed");
        }
        if (!empty($baseParams)) {
            $stmt->bind_param($baseTypes, ...$baseParams);
        }
        $stmt->execute();
        $destinations = formatDestinationRows($stmt->get_result(), $mallsMap);
        $stmt->close();
        sendSuccessResponse($destinations, $counts, $limit, $offset);
        exit;
    }

    // Search across English, Tamil, Hindi names, area, category, tags, overview, things_to_do, AND aliases
    $pattern = '%' . $q . '%';
    $directConditions = $baseConditions;
    $directParams = $baseParams;
    $directTypes = $baseTypes;

    $directConditions[] = "(
        d.name LIKE ? OR d.name_ta LIKE ? OR d.name_hi LIKE ? OR
        d.area LIKE ? OR d.category LIKE ? OR d.search_tags LIKE ? OR
        d.overview LIKE ? OR d.things_to_do LIKE ? OR
        EXISTS (SELECT 1 FROM destination_aliases a WHERE a.destination_id = d.id AND a.alias LIKE ?)
    )";
    for ($i = 0; $i < 9; $i++) {
        $directParams[] = $pattern;
        $directTypes .= 's';
    }

    $whereDirect = implode(" AND ", $directConditions);
    $sqlDirect = "SELECT {$selectCols} FROM destinations d WHERE {$whereDirect}
                  ORDER BY
                    CASE
                        WHEN LOWER(d.name) LIKE LOWER(?) OR d.name_ta LIKE ? OR d.name_hi LIKE ? THEN 1
                        WHEN EXISTS (SELECT 1 FROM destination_aliases a WHERE a.destination_id = d.id AND a.alias LIKE ?) THEN 2
                        WHEN LOWER(d.category) LIKE LOWER(?) THEN 3
                        ELSE 4
                    END ASC,
                    (d.verification_level = 'verified') DESC,
                    d.name ASC{$limitSql}";

    $orderParams = array_merge($directParams, [$pattern, $pattern, $pattern, $pattern, $pattern]);
    $orderTypes = $directTypes . 'sssss';

    $stmt = $conn->prepare($sqlDirect);
    if (!$stmt) {
        throw new Exception("prepare_search_failed");
    }
    $stmt->bind_param($orderTypes, ...$orderParams);
    $stmt->execute();
    $destinations = formatDestinationRows($stmt->get_result(), $mallsMap);
    $stmt->close();

    if (!empty($destinations)) {
        sendSuccessResponse($destinations, $counts, $limit, $offset);
        exit;
    }

    // Fallback search on nearby_attractions
    $fallbackConditions = $baseConditions;
    $fallbackParams = $baseParams;
    $fallbackTypes = $baseTypes;
    $fallbackConditions[] = "d.nearby_attractions LIKE ?";
    $fallbackParams[] = $pattern;
    $fallbackTypes .= 's';

    $whereFallback = implode(" AND ", $fallbackConditions);
    $sqlFallback = "SELECT {$selectCols} FROM destinations d WHERE {$whereFallback} ORDER BY (d.verification_level = 'verified') DESC, d.name ASC{$limitSql}";
    $stmt = $conn->prepare($sqlFallback);
    if (!$stmt) {
        throw new Exception("prepare_fallback_failed");
    }
    $stmt->bind_param($fallbackTypes, ...$fallbackParams);
    $stmt->execute();
    $destinations = formatDestinationRows($stmt->get_result(), $mallsMap);
    $stmt->close();

    sendSuccessResponse($destinations, $counts, $limit, $offset);

} catch (Throwable $e) {
    tc_log_server_error('destinations', $e->getMessage());
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "error_code" => "DESTINATIONS_ERROR",
        "message" => "Unable to retrieve destinations."
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function formatDestinationRows(mysqli_result $result, array $mallsMap): array {
    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $id = (int)$row['id'];
        $rows[] = [
            "id" => $id,
            "name" => $row['name'],
            "name_ta" => $row['name_ta'] ?? null,
            "name_hi" => $row['name_hi'] ?? null,
            "city" => $row['city'],
            "district" => $row['district'] ?? 'Chennai',
            "area" => $row['area'] ?? null,
            "category" => $row['category'],
            "latitude" => $row['latitude'] !== null ? (float)$row['latitude'] : null,
            "longitude" => $row['longitude'] !== null ? (float)$row['longitude'] : null,
            "search_tags" => $row['search_tags'],
            "overview" => $row['overview'],
            "timings" => $row['timings'],
            "entry_fee" => $row['entry_fee'],
            "how_to_reach" => $row['how_to_reach'],
            "nearest_metro" => $row['nearest_metro'] !== null ? StopNameFormatter::clean((string)$row['nearest_metro']) : null,
            "nearest_bus_stop" => $row['nearest_bus_stop'] !== null ? StopNameFormatter::clean((string)$row['nearest_bus_stop']) : null,
            "best_time_to_visit" => $row['best_time_to_visit'],
            "things_to_do" => $row['things_to_do'],
            "safety_tips" => $row['safety_tips'],
            "nearby_attractions" => $row['nearby_attractions'],
            "nearby_malls" => $mallsMap[$id] ?? [],
            "source_url" => $row['source_url'] ?? null,
            "verified_on" => $row['verified_on'] ?? null,
            "is_active" => (int)$row['is_active'],
            "verification_level" => $row['verification_level'] ?? 'verified',
            "timings_status" => $row['timings_status'] ?? 'verified',
            "entry_fee_status" => $row['entry_fee_status'] ?? 'verified',
            "overview_source" => $row['overview_source'] ?? null,
            "overview_licence" => $row['overview_licence'] ?? null,
        ];
    }
    return $rows;
}

function sendSuccessResponse(array $destinations, array $counts, int $limit, int $offset): void {
    http_response_code(200);
    echo json_encode([
        "status" => "success",
        "count" => count($destinations),
        "total_count" => $counts['total'],
        "verified_count" => $counts['verified'],
        "collected_count" => $counts['collected'],
        "limit" => $limit,
        "offset" => $offset,
        "destinations" => $destinations
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}
