<?php
/**
 * Import Script: Chennai Destinations 11-20
 *
 * Controlled import of verified Chennai destinations 11-20 and their aliases.
 * - Enforces pre-import checks (existing 10 records, 55 aliases, 0 duplicates, 0 literal "NULL")
 * - Lets MySQL AUTO_INCREMENT generate the destination IDs (does NOT hard-code IDs)
 * - Inserts 51 aliases linked to the generated destination IDs with language detection (ta, hi, en)
 * - Uses ACID database transaction (full rollback on any error)
 * - Preserves existing records 1-10 and existing 55 aliases
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';
$conn->set_charset('utf8mb4');

function nullIfEmpty(?string $val): ?string {
    if ($val === null) return null;
    $trimmed = trim($val);
    if ($trimmed === '' || strtoupper($trimmed) === 'NULL') {
        return null;
    }
    return $trimmed;
}

function detectAliasLanguage(string $alias): string {
    if (preg_match('/[\x{0B80}-\x{0BFF}]/u', $alias)) {
        return 'ta';
    }
    if (preg_match('/[\x{0900}-\x{097F}]/u', $alias)) {
        return 'hi';
    }
    return 'en';
}

$report = [
    'status' => 'pending',
    'pre_checks' => [],
    'destinations_before' => 0,
    'destinations_after' => 0,
    'aliases_before' => 0,
    'aliases_after' => 0,
    'new_destinations_count' => 0,
    'new_aliases_count' => 0,
    'generated_ids' => [],
    'transaction_committed' => false,
    'error' => null
];

try {
    // =========================================================================
    // 1. PRE-IMPORT CHECKS
    // =========================================================================
    $destCountRes = $conn->query("SELECT COUNT(*) AS total FROM destinations");
    $report['destinations_before'] = (int)$destCountRes->fetch_assoc()['total'];
    if ($report['destinations_before'] !== 10) {
        throw new Exception("Precondition failed: expected exactly 10 destinations, found {$report['destinations_before']}");
    }

    $aliasCountRes = $conn->query("SELECT COUNT(*) AS total FROM destination_aliases");
    $report['aliases_before'] = (int)$aliasCountRes->fetch_assoc()['total'];
    if ($report['aliases_before'] !== 55) {
        throw new Exception("Precondition failed: expected exactly 55 aliases, found {$report['aliases_before']}");
    }

    // Locate CSV
    $csvPaths = [
        __DIR__ . '/../data/chennai_destinations_11_20_clean.csv',
        'C:/Users/SCAD LAB/AndroidStudioProjects/TourCompanion/backend/data/chennai_destinations_11_20_clean.csv',
        'C:/Users/SCAD LAB/Downloads/chennai_destinations_11_20_clean.csv'
    ];
    $csvFile = null;
    foreach ($csvPaths as $p) {
        if (file_exists($p)) {
            $csvFile = $p;
            break;
        }
    }
    if (!$csvFile) {
        throw new Exception("Precondition failed: CSV file not found");
    }

    $handle = fopen($csvFile, 'r');
    if (!$handle) {
        throw new Exception("Precondition failed: unable to open CSV file: $csvFile");
    }

    $headers = fgetcsv($handle);
    if (!$headers) {
        fclose($handle);
        throw new Exception("Precondition failed: CSV file is empty");
    }
    $headers = array_map(function($h) { return trim(trim($h, "\xEF\xBB\xBF")); }, $headers);

    $rows = [];
    while (($data = fgetcsv($handle)) !== false) {
        if (count($data) === count($headers)) {
            $rows[] = array_combine($headers, $data);
        }
    }
    fclose($handle);

    if (count($rows) !== 10) {
        throw new Exception("Precondition failed: expected exactly 10 rows in CSV, found " . count($rows));
    }

    // Duplicate names check
    $names = array_column($rows, 'name');
    if (count($names) !== count(array_unique($names))) {
        throw new Exception("Precondition failed: duplicate destination names found in CSV");
    }

    // Duplicate aliases & literal NULL check
    $csvAliases = [];
    foreach ($rows as $idx => $r) {
        foreach ($r as $k => $v) {
            if (strtoupper(trim($v)) === 'NULL') {
                throw new Exception("Precondition failed: literal 'NULL' string found in row " . ($idx + 1) . " column '$k'");
            }
        }
        $als = array_filter(array_map('trim', explode('|', $r['aliases'])));
        if (count($als) !== count(array_unique($als))) {
            throw new Exception("Precondition failed: duplicate alias within destination '{$r['name']}'");
        }
        foreach ($als as $a) {
            $csvAliases[] = $a;
        }
    }
    if (count($csvAliases) !== count(array_unique($csvAliases))) {
        throw new Exception("Precondition failed: duplicate alias across CSV rows");
    }
    if (count($csvAliases) !== 51) {
        throw new Exception("Precondition failed: expected 51 aliases in CSV, found " . count($csvAliases));
    }

    $report['pre_checks'] = [
        'destinations_count_ok' => true,
        'aliases_count_ok' => true,
        'csv_rows_count_ok' => true,
        'no_duplicate_names' => true,
        'no_duplicate_aliases' => true,
        'no_literal_null' => true
    ];

    // =========================================================================
    // 2. TRANSACTION EXECUTION: INSERT DESTINATIONS & ALIASES
    // =========================================================================
    $conn->begin_transaction();

    $insertDestStmt = $conn->prepare("INSERT INTO destinations (
        name, name_ta, name_hi, city, district, area, category, 
        latitude, longitude, search_tags, overview, timings, entry_fee, 
        how_to_reach, nearest_metro, nearest_bus_stop, best_time_to_visit, 
        visit_duration_min, things_to_do, safety_tips, nearby_attractions, 
        source_url, verified_on, is_active
    ) VALUES (
        ?, ?, ?, ?, ?, ?, ?, 
        ?, ?, ?, ?, ?, ?, 
        ?, ?, ?, ?, 
        ?, ?, ?, ?, 
        ?, ?, 1
    )");

    if (!$insertDestStmt) {
        throw new Exception("Failed to prepare destination insert statement: " . $conn->error);
    }

    $insertAliasStmt = $conn->prepare("INSERT INTO destination_aliases (
        destination_id, alias, language
    ) VALUES (?, ?, ?)");

    if (!$insertAliasStmt) {
        throw new Exception("Failed to prepare alias insert statement: " . $conn->error);
    }

    $insertedDestinations = [];
    $totalAliasesInserted = 0;

    foreach ($rows as $index => $row) {
        $name = trim($row['name']);
        $name_ta = nullIfEmpty($row['name_ta']);
        $name_hi = nullIfEmpty($row['name_hi']);
        $district = nullIfEmpty($row['district']) ?? 'Chennai';
        $area = nullIfEmpty($row['area']);
        $city = nullIfEmpty($row['city']) ?? 'Chennai';
        $category = nullIfEmpty($row['category']) ?? 'Attraction';
        $overview = nullIfEmpty($row['overview']) ?? '';
        $timings = nullIfEmpty($row['timings']);
        $entry_fee = nullIfEmpty($row['entry_fee']);
        $how_to_reach = nullIfEmpty($row['how_to_reach']) ?? '';
        $best_time = nullIfEmpty($row['best_time']) ?? '';
        $visit_duration_min = nullIfEmpty($row['visit_duration_min']) !== null ? (int)$row['visit_duration_min'] : null;
        $things_to_do = nullIfEmpty($row['things_to_do']) ?? '';
        $safety_tips = nullIfEmpty($row['safety_tips']) ?? '';
        $nearby_attractions = nullIfEmpty($row['nearby_attractions']) ?? '';
        $latitude = nullIfEmpty($row['latitude']) !== null ? (float)$row['latitude'] : null;
        $longitude = nullIfEmpty($row['longitude']) !== null ? (float)$row['longitude'] : null;
        $nearest_metro = nullIfEmpty($row['nearest_metro']);
        $nearest_bus_stop = nullIfEmpty($row['nearest_bus_stop']);
        $source_url = nullIfEmpty($row['source_url']);
        $verified_on = nullIfEmpty($row['verified_on']) ?? '2026-11-18';
        $aliasesRaw = trim($row['aliases'] ?? '');

        // Search tags: lowercase, comma-separated derived from name + aliases
        $searchTagsArray = array_filter(array_map('trim', explode('|', $aliasesRaw)));
        $searchTagsArray[] = $name;
        $searchTags = strtolower(implode(', ', array_unique($searchTagsArray)));

        // 23 variables bound to:
        // 7 s (name, name_ta, name_hi, city, district, area, category)
        // 2 d (latitude, longitude)
        // 8 s (search_tags, overview, timings, entry_fee, how_to_reach, nearest_metro, nearest_bus_stop, best_time_to_visit)
        // 1 i (visit_duration_min)
        // 5 s (things_to_do, safety_tips, nearby_attractions, source_url, verified_on)
        // Total types: 7 + 2 + 8 + 1 + 5 = 23
        $insertDestStmt->bind_param(
            "sssssssddssssssssisssss",
            $name,
            $name_ta,
            $name_hi,
            $city,
            $district,
            $area,
            $category,
            $latitude,
            $longitude,
            $searchTags,
            $overview,
            $timings,
            $entry_fee,
            $how_to_reach,
            $nearest_metro,
            $nearest_bus_stop,
            $best_time,
            $visit_duration_min,
            $things_to_do,
            $safety_tips,
            $nearby_attractions,
            $source_url,
            $verified_on
        );

        if (!$insertDestStmt->execute()) {
            throw new Exception("Failed to insert destination '$name': " . $insertDestStmt->error);
        }

        // AUTO_INCREMENT generated ID
        $generatedId = (int)$conn->insert_id;
        if ($generatedId <= 0) {
            throw new Exception("Failed to retrieve generated insert_id for '$name'");
        }

        $insertedDestinations[] = [
            'id' => $generatedId,
            'name' => $name,
            'category' => $category,
            'area' => $area,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'visit_duration_min' => $visit_duration_min
        ];
        $report['generated_ids'][] = $generatedId;

        // Insert aliases referencing the generated ID
        if ($aliasesRaw !== '') {
            $aliases = explode('|', $aliasesRaw);
            foreach ($aliases as $alias) {
                $alias = trim($alias);
                if ($alias === '') continue;
                $lang = detectAliasLanguage($alias);
                $insertAliasStmt->bind_param("iss", $generatedId, $alias, $lang);
                if (!$insertAliasStmt->execute()) {
                    throw new Exception("Failed to insert alias '$alias' for destination ID $generatedId: " . $insertAliasStmt->error);
                }
                $totalAliasesInserted++;
            }
        }
    }

    $insertDestStmt->close();
    $insertAliasStmt->close();

    if (count($insertedDestinations) !== 10) {
        throw new Exception("Integrity check failed: expected 10 inserted destinations, got " . count($insertedDestinations));
    }
    if ($totalAliasesInserted !== 51) {
        throw new Exception("Integrity check failed: expected 51 inserted aliases, got $totalAliasesInserted");
    }

    // Commit transaction
    $conn->commit();
    $report['transaction_committed'] = true;
    $report['status'] = 'success';
    $report['new_destinations_count'] = count($insertedDestinations);
    $report['new_aliases_count'] = $totalAliasesInserted;

    // Post-import counts
    $afterDest = $conn->query("SELECT COUNT(*) AS total FROM destinations");
    $report['destinations_after'] = (int)$afterDest->fetch_assoc()['total'];

    $afterAlias = $conn->query("SELECT COUNT(*) AS total FROM destination_aliases");
    $report['aliases_after'] = (int)$afterAlias->fetch_assoc()['total'];

    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    if ($conn && $conn->ping()) {
        try {
            $conn->rollback();
        } catch (Throwable $rb) {
            // ignore rollback error
        }
    }
    $report['status'] = 'error';
    $report['error'] = $e->getMessage();
    $report['transaction_committed'] = false;
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit(1);
}
