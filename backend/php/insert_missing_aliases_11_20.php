<?php
/**
 * Data-Only Fix: Insert exactly 7 missing destination aliases
 *
 * 1. ID 12: 'Lighthouse' (en)
 * 2. ID 13: 'எம்ஜிஆர் நினைவிடம்' (ta)
 * 3. ID 13: 'एमजीआर मेमोरियल' (hi)
 * 4. ID 17: 'ஆர்மீனியன் தேவாலயம்' (ta)
 * 5. ID 17: 'आर्मेनियन चर्च' (hi)
 * 6. ID 20: 'லஸ் சர்ச்' (ta)
 * 7. ID 14: 'अन्ना मेमोरियल' (hi)
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';
$conn->set_charset('utf8mb4');

$targetAliases = [
    [
        'destination_id' => 12,
        'expected_name' => 'Chennai Lighthouse',
        'alias' => 'Lighthouse',
        'language' => 'en'
    ],
    [
        'destination_id' => 13,
        'expected_name' => 'M.G.R. and Amma Memorial',
        'alias' => 'எம்ஜிஆர் நினைவிடம்',
        'language' => 'ta'
    ],
    [
        'destination_id' => 13,
        'expected_name' => 'M.G.R. and Amma Memorial',
        'alias' => 'एमजीआर मेमोरियल',
        'language' => 'hi'
    ],
    [
        'destination_id' => 17,
        'expected_name' => 'Armenian Church',
        'alias' => 'ஆர்மீனியன் தேவாலயம்',
        'language' => 'ta'
    ],
    [
        'destination_id' => 17,
        'expected_name' => 'Armenian Church',
        'alias' => 'आर्मेनियन चर्च',
        'language' => 'hi'
    ],
    [
        'destination_id' => 20,
        'expected_name' => 'Our Lady of Light Church (Luz Church)',
        'alias' => 'லஸ் சர்ச்',
        'language' => 'ta'
    ],
    [
        'destination_id' => 14,
        'expected_name' => 'Anna Memorial',
        'alias' => 'अन्ना मेमोरियल',
        'language' => 'hi'
    ]
];

$report = [
    'status' => 'pending',
    'destinations_before' => 0,
    'destinations_after' => 0,
    'aliases_before' => 0,
    'aliases_after' => 0,
    'verified_target_destinations' => [],
    'aliases_already_present' => [],
    'aliases_inserted' => [],
    'conflicts' => [],
    'transaction_committed' => false,
    'error' => null
];

try {
    // 1. Check destination count & alias count before
    $dCountRes = $conn->query("SELECT COUNT(*) AS total FROM destinations");
    $report['destinations_before'] = (int)$dCountRes->fetch_assoc()['total'];
    if ($report['destinations_before'] !== 20) {
        throw new Exception("Precondition failed: expected exactly 20 destinations, found {$report['destinations_before']}");
    }

    $aCountRes = $conn->query("SELECT COUNT(*) AS total FROM destination_aliases");
    $report['aliases_before'] = (int)$aCountRes->fetch_assoc()['total'];

    // 2. Verify destination IDs 12, 13, 14, 17, 20
    $checkedDestIds = [];
    foreach ($targetAliases as $item) {
        $destId = $item['destination_id'];
        if (!isset($checkedDestIds[$destId])) {
            $stmt = $conn->prepare("SELECT id, name FROM destinations WHERE id = ?");
            $stmt->bind_param("i", $destId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row) {
                throw new Exception("Destination ID $destId not found in database");
            }
            if ($row['name'] !== $item['expected_name']) {
                throw new Exception("Destination ID $destId name mismatch: expected '{$item['expected_name']}', found '{$row['name']}'");
            }
            $checkedDestIds[$destId] = $row['name'];
        }
    }
    $report['verified_target_destinations'] = $checkedDestIds;

    // 3. Check for any conflicts or already present aliases
    $toInsert = [];
    foreach ($targetAliases as $item) {
        $stmt = $conn->prepare("SELECT destination_id, alias, language FROM destination_aliases WHERE alias = ?");
        $stmt->bind_param("s", $item['alias']);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($existing) {
            if ((int)$existing['destination_id'] === $item['destination_id']) {
                $report['aliases_already_present'][] = [
                    'alias' => $item['alias'],
                    'destination_id' => $item['destination_id'],
                    'language' => $existing['language']
                ];
            } else {
                $report['conflicts'][] = [
                    'alias' => $item['alias'],
                    'target_destination_id' => $item['destination_id'],
                    'existing_destination_id' => (int)$existing['destination_id']
                ];
            }
        } else {
            $toInsert[] = $item;
        }
    }

    if (!empty($report['conflicts'])) {
        throw new Exception("Conflict detected: alias already assigned to a different destination!");
    }

    // 4. Begin transaction
    $conn->begin_transaction();

    $insertStmt = $conn->prepare("INSERT INTO destination_aliases (destination_id, alias, language) VALUES (?, ?, ?)");
    if (!$insertStmt) {
        throw new Exception("Failed to prepare alias insert statement: " . $conn->error);
    }

    foreach ($toInsert as $item) {
        $insertStmt->bind_param("iss", $item['destination_id'], $item['alias'], $item['language']);
        if (!$insertStmt->execute()) {
            throw new Exception("Failed to insert alias '{$item['alias']}' for destination ID {$item['destination_id']}: " . $insertStmt->error);
        }
        $report['aliases_inserted'][] = [
            'destination_id' => $item['destination_id'],
            'canonical_name' => $item['expected_name'],
            'alias' => $item['alias'],
            'language' => $item['language']
        ];
    }
    $insertStmt->close();

    // 5. Commit transaction
    $conn->commit();
    $report['transaction_committed'] = true;
    $report['status'] = 'success';

    // 6. Post-insertion verification
    $dCountAfter = $conn->query("SELECT COUNT(*) AS total FROM destinations");
    $report['destinations_after'] = (int)$dCountAfter->fetch_assoc()['total'];

    $aCountAfter = $conn->query("SELECT COUNT(*) AS total FROM destination_aliases");
    $report['aliases_after'] = (int)$aCountAfter->fetch_assoc()['total'];

    // Verify all 7 aliases map to the correct destination IDs
    $report['mapping_verification'] = [];
    foreach ($targetAliases as $item) {
        $stmt = $conn->prepare("SELECT a.destination_id, d.name AS canonical_name, a.alias, a.language 
                                FROM destination_aliases a 
                                JOIN destinations d ON a.destination_id = d.id 
                                WHERE a.alias = ?");
        $stmt->bind_param("s", $item['alias']);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $ok = ($row && (int)$row['destination_id'] === $item['destination_id'] && $row['language'] === $item['language']);
        $report['mapping_verification'][] = [
            'alias' => $item['alias'],
            'expected_id' => $item['destination_id'],
            'resolved_id' => $row ? (int)$row['destination_id'] : null,
            'canonical_name' => $row ? $row['canonical_name'] : null,
            'language' => $row ? $row['language'] : null,
            'status' => $ok ? 'VERIFIED' : 'FAILED'
        ];
    }

    // Verify no duplicates in table
    $dupRes = $conn->query("SELECT alias, destination_id, COUNT(*) as c FROM destination_aliases GROUP BY alias, destination_id HAVING c > 1");
    $report['duplicate_alias_count'] = $dupRes->num_rows;

    // Verify destinations 1-10 untouched
    $origRes = $conn->query("SELECT COUNT(*) AS total FROM destinations WHERE id <= 10");
    $report['destinations_1_to_10_count'] = (int)$origRes->fetch_assoc()['total'];

    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    if ($conn && $conn->ping()) {
        try {
            $conn->rollback();
        } catch (Throwable $rb) {}
    }
    $report['status'] = 'error';
    $report['error'] = $e->getMessage();
    $report['transaction_committed'] = false;
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit(1);
}
