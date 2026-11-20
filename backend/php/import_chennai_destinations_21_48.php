<?php
/**
 * Import Script: Chennai Destinations 21-48
 *
 * Safe, controlled import of verified Chennai destinations 21-48 and their aliases.
 * - Reads and validates backend/data/chennai_destinations_21_48_clean.csv
 * - Enforces pre-import checks (20 existing destinations, 113 existing aliases)
 * - Validates exactly 23 columns and exactly 28 destination rows
 * - Validates coordinate bounds, visit durations, verified_on = 2026-11-19
 * - Validates no literal "NULL" or "null" strings
 * - Semicolon-delimited aliases split and mapped to ta / hi / en
 * - Enforces MySQL collation-aware (utf8mb4_unicode_ci) alias uniqueness checks
 *   (detects case-insensitivity, whitespace variants, and Unicode collation collisions)
 * - Zero write queries executed when $DRY_RUN is true or --validate-only flag is set
 * - Uses AUTO_INCREMENT IDs and ACID transaction with rollback on failure when executing
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

// =============================================================================
// DRY-RUN SAFETY SWITCH
// $DRY_RUN is set to false as requested.
// Pass --validate-only on CLI to perform safe validation with ZERO database writes.
// =============================================================================
$DRY_RUN = false;
$VALIDATE_ONLY = in_array('--validate-only', $argv ?? []) || in_array('--dry-run', $argv ?? []);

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

$expectedHeaders = [
    'name', 'name_ta', 'name_hi', 'district', 'area', 'category',
    'aliases', 'overview', 'timings', 'entry_fee', 'how_to_reach',
    'best_time', 'visit_duration_min', 'things_to_do', 'safety_tips',
    'nearby_attractions', 'latitude', 'longitude', 'nearest_metro',
    'nearest_bus_stop', 'source_url', 'verified_on', 'story_30sec'
];

$report = [
    'dry_run' => $DRY_RUN,
    'validate_only' => $VALIDATE_ONLY,
    'status' => 'pending',
    'writes_executed' => 0,
    'pre_checks' => [],
    'destinations_before' => 0,
    'aliases_before' => 0,
    'csv_rows_count' => 0,
    'csv_aliases_count' => 0,
    'alias_language_breakdown' => ['ta' => 0, 'hi' => 0, 'en' => 0],
    'mysql_collation_intra_collisions' => [],
    'mysql_collation_cross_collisions' => [],
    'destination_conflicts' => [],
    'alias_conflicts' => [],
    'inserted_destinations' => [],
    'destinations_after' => 0,
    'aliases_after' => 0,
    'transaction_committed' => false,
    'post_import_verification' => [],
    'error' => null
];

try {
    // =========================================================================
    // 1. PRE-IMPORT CHECKS ON EXISTING DATABASE STATE
    // =========================================================================
    $destCountRes = $conn->query("SELECT COUNT(*) AS total FROM destinations");
    if (!$destCountRes) {
        throw new Exception("Failed to query destinations table: " . $conn->error);
    }
    $report['destinations_before'] = (int)$destCountRes->fetch_assoc()['total'];
    if ($report['destinations_before'] !== 20) {
        throw new Exception("Precondition failed: expected exactly 20 existing destinations (1-20), found {$report['destinations_before']}");
    }

    $aliasCountRes = $conn->query("SELECT COUNT(*) AS total FROM destination_aliases");
    if (!$aliasCountRes) {
        throw new Exception("Failed to query destination_aliases table: " . $conn->error);
    }
    $report['aliases_before'] = (int)$aliasCountRes->fetch_assoc()['total'];
    if ($report['aliases_before'] !== 113) {
        throw new Exception("Precondition failed: expected exactly 113 existing aliases, found {$report['aliases_before']}");
    }

    // Capture existing destinations 1-20 baseline
    $dest1_20_res = $conn->query("SELECT id, name FROM destinations WHERE id <= 20 ORDER BY id ASC");
    $dest1_20_before = [];
    while ($row = $dest1_20_res->fetch_assoc()) {
        $dest1_20_before[(int)$row['id']] = $row['name'];
    }

    // =========================================================================
    // 2. LOCATE & PARSE CSV FILE
    // =========================================================================
    $csvPaths = [
        __DIR__ . '/../data/chennai_destinations_21_48_clean.csv',
        'C:/Users/SCAD LAB/AndroidStudioProjects/TourCompanion/backend/data/chennai_destinations_21_48_clean.csv'
    ];
    $csvFile = null;
    foreach ($csvPaths as $p) {
        if (file_exists($p)) {
            $csvFile = $p;
            break;
        }
    }
    if (!$csvFile) {
        throw new Exception("Precondition failed: CSV file not found at expected paths");
    }

    $handle = fopen($csvFile, 'r');
    if (!$handle) {
        throw new Exception("Precondition failed: unable to open CSV file: $csvFile");
    }

    $rawHeaders = fgetcsv($handle);
    if (!$rawHeaders) {
        fclose($handle);
        throw new Exception("Precondition failed: CSV file is empty");
    }
    $headers = array_map(function($h) { return trim(trim($h, "\xEF\xBB\xBF")); }, $rawHeaders);

    if (count($headers) !== 23) {
        fclose($handle);
        throw new Exception("Header column count mismatch: expected exactly 23 columns, found " . count($headers));
    }

    if ($headers !== $expectedHeaders) {
        fclose($handle);
        $diff = array_diff($expectedHeaders, $headers);
        throw new Exception("Header names mismatch. Missing or unexpected: " . implode(', ', $diff));
    }

    $rows = [];
    $lineNum = 1;
    while (($data = fgetcsv($handle)) !== false) {
        $lineNum++;
        if (count($data) !== count($headers)) {
            fclose($handle);
            throw new Exception("Column count mismatch at CSV line $lineNum: expected 23, found " . count($data));
        }
        $rows[] = array_combine($headers, $data);
    }
    fclose($handle);

    $report['csv_rows_count'] = count($rows);
    if ($report['csv_rows_count'] !== 28) {
        throw new Exception("Precondition failed: expected exactly 28 rows in CSV (destinations 21-48), found " . count($rows));
    }

    // =========================================================================
    // 3. ROW-LEVEL VALIDATION & MYSQL COLLATION-AWARE ALIAS CHECKS
    // =========================================================================
    $names = [];
    $allAliases = [];
    $expectedAliasesPerDestination = [];

    // Prepared statement to test pairs under MySQL's actual utf8mb4_unicode_ci collation
    $pairCheckStmt = $conn->prepare("
        SELECT (CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci) AS matches
    ");
    if (!$pairCheckStmt) {
        throw new Exception("Failed to prepare MySQL collation comparison statement: " . $conn->error);
    }

    foreach ($rows as $idx => $r) {
        $destNum = $idx + 21;
        $name = trim($r['name']);

        if ($name === '') {
            $pairCheckStmt->close();
            throw new Exception("Row $destNum has empty destination name");
        }

        // Check for literal NULL string in any field
        foreach ($r as $col => $val) {
            $trimmedVal = trim($val);
            if (strcasecmp($trimmedVal, 'null') === 0) {
                $pairCheckStmt->close();
                throw new Exception("Literal 'NULL' string found in destination #$destNum ('$name'), column '$col'");
            }
        }

        // Validate verified_on = 2026-11-19
        if (trim($r['verified_on']) !== '2026-11-19') {
            $pairCheckStmt->close();
            throw new Exception("Destination #$destNum ('$name') has unexpected verified_on: '{$r['verified_on']}' (expected 2026-11-19)");
        }

        // Validate coordinates
        if (!is_numeric($r['latitude']) || !is_numeric($r['longitude'])) {
            $pairCheckStmt->close();
            throw new Exception("Destination #$destNum ('$name') has non-numeric coordinates: lat='{$r['latitude']}', lon='{$r['longitude']}'");
        }
        $lat = (float)$r['latitude'];
        $lon = (float)$r['longitude'];
        if ($lat < 12.0 || $lat > 14.0 || $lon < 79.5 || $lon > 81.0) {
            $pairCheckStmt->close();
            throw new Exception("Destination #$destNum ('$name') coordinates out of Chennai region bounds: lat=$lat, lon=$lon");
        }

        // Validate visit_duration_min
        if (!is_numeric($r['visit_duration_min']) || (int)$r['visit_duration_min'] <= 0) {
            $pairCheckStmt->close();
            throw new Exception("Destination #$destNum ('$name') has invalid visit_duration_min: '{$r['visit_duration_min']}'");
        }

        // Validate semicolon-separated aliases
        $aliasesRaw = trim($r['aliases']);
        if ($aliasesRaw === '') {
            $pairCheckStmt->close();
            throw new Exception("Destination #$destNum ('$name') has empty aliases field");
        }
        $rowAliases = array_filter(array_map('trim', explode(';', $aliasesRaw)));
        if (empty($rowAliases)) {
            $pairCheckStmt->close();
            throw new Exception("Destination #$destNum ('$name') produced 0 valid aliases after semicolon split");
        }

        // Intra-destination exact and MySQL-collation-aware duplicate check
        $alsCount = count($rowAliases);
        for ($i = 0; $i < $alsCount; $i++) {
            for ($j = $i + 1; $j < $alsCount; $j++) {
                $a1 = $rowAliases[$i];
                $a2 = $rowAliases[$j];

                // Check exact string or whitespace-normalized collision
                $normA1 = preg_replace('/\s+/u', ' ', trim($a1));
                $normA2 = preg_replace('/\s+/u', ' ', trim($a2));
                if (strcasecmp($normA1, $normA2) === 0) {
                    $pairCheckStmt->close();
                    throw new Exception("Destination #$destNum ('$name') has case-insensitive/whitespace duplicate aliases: '$a1' vs '$a2'");
                }

                // Check MySQL actual utf8mb4_unicode_ci collation comparison
                $pairCheckStmt->bind_param("ss", $a1, $a2);
                $pairCheckStmt->execute();
                $isMatch = (int)$pairCheckStmt->get_result()->fetch_assoc()['matches'];
                if ($isMatch === 1) {
                    $report['mysql_collation_intra_collisions'][] = [
                        'dest_index' => $destNum,
                        'dest_name' => $name,
                        'alias1' => $a1,
                        'alias2' => $a2
                    ];
                    $pairCheckStmt->close();
                    throw new Exception("Destination #$destNum ('$name') alias collision under MySQL utf8mb4_unicode_ci collation: '$a1' matches '$a2'");
                }
            }
        }

        foreach ($rowAliases as $alias) {
            $lang = detectAliasLanguage($alias);
            $report['alias_language_breakdown'][$lang]++;
            $allAliases[] = [
                'dest_index' => $destNum,
                'dest_name' => $name,
                'alias' => $alias
            ];
        }

        $names[] = $name;
        $expectedAliasesPerDestination[$name] = $rowAliases;
    }

    $pairCheckStmt->close();
    $report['csv_aliases_count'] = count($allAliases);

    if ($report['csv_aliases_count'] !== 128) {
        throw new Exception("Precondition failed: expected exactly 128 aliases across the 28 destinations, found " . $report['csv_aliases_count']);
    }

    // Duplicate destination names within CSV check
    if (count($names) !== count(array_unique($names))) {
        throw new Exception("Duplicate destination names detected within the CSV dataset");
    }

    // =========================================================================
    // 4. DATABASE CONFLICT CHECKS (READ-ONLY)
    // =========================================================================
    $destCheckStmt = $conn->prepare("SELECT id, name FROM destinations WHERE name = ?");
    if (!$destCheckStmt) {
        throw new Exception("Failed to prepare destination check statement: " . $conn->error);
    }

    foreach ($names as $name) {
        $destCheckStmt->bind_param("s", $name);
        $destCheckStmt->execute();
        $res = $destCheckStmt->get_result();
        if ($res && $res->num_rows > 0) {
            $existing = $res->fetch_assoc();
            $report['destination_conflicts'][] = [
                'name' => $name,
                'existing_id' => (int)$existing['id']
            ];
        }
    }
    $destCheckStmt->close();

    // Check all CSV aliases against existing DB destination_aliases (1-20)
    // MySQL uses table column collation utf8mb4_unicode_ci automatically
    $aliasCheckStmt = $conn->prepare("
        SELECT da.id, da.destination_id, da.alias, d.name AS destination_name
        FROM destination_aliases da
        JOIN destinations d ON da.destination_id = d.id
        WHERE da.alias = ?
    ");
    if (!$aliasCheckStmt) {
        throw new Exception("Failed to prepare alias check statement: " . $conn->error);
    }

    foreach ($allAliases as $entry) {
        $alias = $entry['alias'];
        $aliasCheckStmt->bind_param("s", $alias);
        $aliasCheckStmt->execute();
        $res = $aliasCheckStmt->get_result();
        if ($res && $res->num_rows > 0) {
            $existing = $res->fetch_assoc();
            $report['alias_conflicts'][] = [
                'alias' => $alias,
                'csv_dest_index' => $entry['dest_index'],
                'csv_dest_name' => $entry['dest_name'],
                'existing_destination_id' => (int)$existing['destination_id'],
                'existing_destination_name' => $existing['destination_name']
            ];
        }
    }
    $aliasCheckStmt->close();

    if (!empty($report['destination_conflicts'])) {
        throw new Exception("Destination name conflicts found with existing database records: " . json_encode($report['destination_conflicts']));
    }

    if (!empty($report['alias_conflicts'])) {
        throw new Exception("Alias conflicts found with existing database records: " . json_encode($report['alias_conflicts']));
    }

    $report['pre_checks'] = [
        'destinations_count_before' => $report['destinations_before'] === 20,
        'aliases_count_before' => $report['aliases_before'] === 113,
        'csv_column_count_ok' => true,
        'csv_row_count_ok' => true,
        'aliases_count_is_128' => $report['csv_aliases_count'] === 128,
        'no_duplicate_destination_names' => true,
        'no_mysql_collation_intra_collisions' => empty($report['mysql_collation_intra_collisions']),
        'no_literal_null_values' => true,
        'all_verified_on_valid' => true,
        'all_coordinates_valid' => true,
        'all_durations_valid' => true,
        'zero_destination_name_conflicts' => empty($report['destination_conflicts']),
        'zero_alias_conflicts' => empty($report['alias_conflicts'])
    ];

    // =========================================================================
    // 5. SAFE VALIDATION / DRY-RUN EXIT (ZERO WRITES)
    // =========================================================================
    if ($DRY_RUN || $VALIDATE_ONLY) {
        $report['status'] = $VALIDATE_ONLY ? 'validation_success' : 'dry_run_success';
        $report['writes_executed'] = 0;
        $report['destinations_after'] = $report['destinations_before'];
        $report['aliases_after'] = $report['aliases_before'];
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit(0);
    }

    // =========================================================================
    // 6. LIVE TRANSACTION EXECUTION ($DRY_RUN = FALSE)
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

    $insertedDestCount = 0;
    $insertedAliasCount = 0;
    $generatedIds = [];

    foreach ($rows as $row) {
        $name = trim($row['name']);
        $name_ta = nullIfEmpty($row['name_ta']);
        $name_hi = nullIfEmpty($row['name_hi']);
        $city = 'Chennai';
        $district = nullIfEmpty($row['district']) ?? 'Chennai';
        $area = nullIfEmpty($row['area']);
        $category = nullIfEmpty($row['category']) ?? 'Attraction';
        $latitude = (float)$row['latitude'];
        $longitude = (float)$row['longitude'];

        // Derive search_tags from semicolon aliases + destination name
        $searchTagsArray = array_filter(array_map('trim', explode(';', $row['aliases'])));
        $searchTagsArray[] = $name;
        $searchTags = strtolower(implode(', ', array_unique($searchTagsArray)));

        $overview = nullIfEmpty($row['overview']) ?? '';
        $timings = nullIfEmpty($row['timings']);
        $entry_fee = nullIfEmpty($row['entry_fee']);
        $how_to_reach = nullIfEmpty($row['how_to_reach']) ?? '';
        $nearest_metro = nullIfEmpty($row['nearest_metro']);
        $nearest_bus_stop = nullIfEmpty($row['nearest_bus_stop']);
        $best_time = nullIfEmpty($row['best_time']) ?? '';
        $visit_duration_min = (int)$row['visit_duration_min'];
        $things_to_do = nullIfEmpty($row['things_to_do']) ?? '';
        $safety_tips = nullIfEmpty($row['safety_tips']) ?? '';
        $nearby_attractions = nullIfEmpty($row['nearby_attractions']) ?? '';
        $source_url = nullIfEmpty($row['source_url']);
        $verified_on = trim($row['verified_on']);

        // 23 bound parameters: 7s, 2d, 8s, 1i, 5s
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

        $generatedId = (int)$conn->insert_id;
        if ($generatedId <= 0) {
            throw new Exception("Invalid auto-generated insert_id for destination '$name'");
        }
        $generatedIds[] = $generatedId;
        $insertedDestCount++;

        // Insert aliases for this destination
        $aliases = array_filter(array_map('trim', explode(';', $row['aliases'])));
        $aliasesThisDest = [];
        foreach ($aliases as $alias) {
            $lang = detectAliasLanguage($alias);
            $insertAliasStmt->bind_param("iss", $generatedId, $alias, $lang);
            if (!$insertAliasStmt->execute()) {
                throw new Exception("Failed to insert alias '$alias' for dest ID $generatedId: " . $insertAliasStmt->error);
            }
            $insertedAliasCount++;
            $aliasesThisDest[] = ['alias' => $alias, 'language' => $lang];
        }

        $report['inserted_destinations'][] = [
            'id' => $generatedId,
            'name' => $name,
            'name_ta' => $name_ta,
            'name_hi' => $name_hi,
            'area' => $area,
            'category' => $category,
            'aliases_count' => count($aliasesThisDest),
            'aliases' => $aliasesThisDest
        ];
    }

    $insertDestStmt->close();
    $insertAliasStmt->close();

    if ($insertedDestCount !== 28) {
        throw new Exception("Integrity check failed: expected 28 inserted destinations, got $insertedDestCount");
    }
    if ($insertedAliasCount !== 128) {
        throw new Exception("Integrity check failed: expected 128 inserted aliases, got $insertedAliasCount");
    }

    // Commit transaction
    $conn->commit();
    $report['transaction_committed'] = true;
    $report['status'] = 'success';
    $report['writes_executed'] = $insertedDestCount + $insertedAliasCount;

    // =========================================================================
    // 7. POST-COMMIT INTEGRITY VERIFICATION
    // =========================================================================
    // Check 1: Total destinations count = 48
    $afterDestRes = $conn->query("SELECT COUNT(*) AS total FROM destinations");
    $report['destinations_after'] = (int)$afterDestRes->fetch_assoc()['total'];
    $postVerification['destinations_count_is_48'] = ($report['destinations_after'] === 48);

    // Check 2: Total aliases count = 241
    $afterAliasRes = $conn->query("SELECT COUNT(*) AS total FROM destination_aliases");
    $report['aliases_after'] = (int)$afterAliasRes->fetch_assoc()['total'];
    $postVerification['aliases_count_is_241'] = ($report['aliases_after'] === 241);

    // Check 3: Destination IDs 1-48 exist without gaps
    $allIdsRes = $conn->query("SELECT id FROM destinations ORDER BY id ASC");
    $existingIds = [];
    while ($r = $allIdsRes->fetch_assoc()) {
        $existingIds[] = (int)$r['id'];
    }
    $expectedIds = range(1, 48);
    $postVerification['destination_ids_1_to_48_exist'] = ($existingIds === $expectedIds);

    // Check 4: Destinations 1-20 remain completely unchanged
    $dest1_20_after_res = $conn->query("SELECT id, name FROM destinations WHERE id <= 20 ORDER BY id ASC");
    $dest1_20_after = [];
    while ($r = $dest1_20_after_res->fetch_assoc()) {
        $dest1_20_after[(int)$r['id']] = $r['name'];
    }
    $postVerification['destinations_1_to_20_unchanged'] = ($dest1_20_before === $dest1_20_after);

    // Check 5: No duplicate destination names
    $dupNameRes = $conn->query("SELECT name, COUNT(*) as cnt FROM destinations GROUP BY name HAVING cnt > 1");
    $postVerification['no_duplicate_destination_names'] = ($dupNameRes->num_rows === 0);

    // Check 6: No duplicate (alias, destination_id) pairs
    $dupAliasPairRes = $conn->query("SELECT alias, destination_id, COUNT(*) as cnt FROM destination_aliases GROUP BY alias, destination_id HAVING cnt > 1");
    $postVerification['no_duplicate_alias_dest_pairs'] = ($dupAliasPairRes->num_rows === 0);

    // Check 7: No literal 'NULL' strings in any new destinations
    $literalNullCheck = $conn->query("
        SELECT id, name FROM destinations
        WHERE id >= 21 AND (
            name = 'NULL' OR name_ta = 'NULL' OR name_hi = 'NULL' OR
            area = 'NULL' OR category = 'NULL' OR overview = 'NULL' OR
            timings = 'NULL' OR entry_fee = 'NULL' OR how_to_reach = 'NULL' OR
            nearest_metro = 'NULL' OR nearest_bus_stop = 'NULL' OR
            best_time_to_visit = 'NULL' OR things_to_do = 'NULL' OR
            safety_tips = 'NULL' OR nearby_attractions = 'NULL' OR
            source_url = 'NULL'
        )
    ");
    $postVerification['no_literal_null_in_new_destinations'] = ($literalNullCheck->num_rows === 0);

    // Check 8: All 28 new destinations have verified_on = 2026-11-19
    $verifiedCheck = $conn->query("SELECT COUNT(*) as cnt FROM destinations WHERE id >= 21 AND verified_on = '2026-11-19'");
    $postVerification['all_28_new_destinations_verified_on_2026_11_19'] = ((int)$verifiedCheck->fetch_assoc()['cnt'] === 28);

    // Check 9: All 28 new destinations are active (is_active = 1)
    $activeCheck = $conn->query("SELECT COUNT(*) as cnt FROM destinations WHERE id >= 21 AND is_active = 1");
    $postVerification['all_28_new_destinations_active'] = ((int)$activeCheck->fetch_assoc()['cnt'] === 28);

    // Check 10: Every new destination has its expected aliases
    $aliasesMatched = true;
    foreach ($report['inserted_destinations'] as $dest) {
        $destId = $dest['id'];
        $destName = $dest['name'];
        $expected = $expectedAliasesPerDestination[$destName];
        $actualRes = $conn->query("SELECT alias FROM destination_aliases WHERE destination_id = $destId");
        $actual = [];
        while ($ar = $actualRes->fetch_assoc()) {
            $actual[] = $ar['alias'];
        }
        sort($expected);
        sort($actual);
        if ($expected !== $actual) {
            $aliasesMatched = false;
            break;
        }
    }
    $postVerification['every_new_destination_has_expected_aliases'] = $aliasesMatched;

    // Check 11: Tamil and Hindi UTF-8 validity
    $utf8Check = $conn->query("SELECT id, name_ta, name_hi FROM destinations WHERE id >= 21");
    $allUtf8Valid = true;
    while ($ur = $utf8Check->fetch_assoc()) {
        if (!mb_check_encoding($ur['name_ta'], 'UTF-8') || !mb_check_encoding($ur['name_hi'], 'UTF-8')) {
            $allUtf8Valid = false;
            break;
        }
    }
    $postVerification['tamil_hindi_utf8_valid'] = $allUtf8Valid;

    $report['post_import_verification'] = $postVerification;

    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    if (!$DRY_RUN && !$VALIDATE_ONLY && isset($conn) && $conn instanceof mysqli && $conn->ping()) {
        try {
            $conn->rollback();
        } catch (Throwable $rb) {
            // suppress rollback error
        }
    }
    $report['status'] = 'error';
    $report['error'] = $e->getMessage();
    $report['transaction_committed'] = false;
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit(1);
}
