<?php
declare(strict_types=1);

/**
 * Migration: Add missing verified destination aliases for short-name & spacing variants.
 *
 * - Destination 33 ("Theosophical Society, Adyar") -> "Theosophical Society"
 * - Destination 53 ("Phoenix Marketcity Chennai")  -> "Phoenix Market City Chennai"
 *
 * Idempotent: Safe to run multiple times via uq_alias (alias, destination_id).
 */

require_once __DIR__ . '/../config.php';

echo "=== Add Missing Destination Aliases Migration ===\n\n";

$aliasesToAdd = [
    [
        'destination_id' => 33,
        'expected_name'  => 'Theosophical Society, Adyar',
        'alias'          => 'Theosophical Society',
        'language'       => 'en',
    ],
    [
        'destination_id' => 53,
        'expected_name'  => 'Phoenix Marketcity Chennai',
        'alias'          => 'Phoenix Market City Chennai',
        'language'       => 'en',
    ],
];

$conn->begin_transaction();

try {
    $checkStmt = $conn->prepare("SELECT id, name FROM destinations WHERE id = ? AND is_active = 1");
    $insertStmt = $conn->prepare(
        "INSERT INTO destination_aliases (destination_id, alias, language)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE language = VALUES(language)"
    );

    foreach ($aliasesToAdd as $entry) {
        $destId = $entry['destination_id'];
        $checkStmt->bind_param("i", $destId);
        $checkStmt->execute();
        $row = $checkStmt->get_result()->fetch_assoc();

        if (!$row) {
            throw new RuntimeException("Active destination ID {$destId} not found.");
        }
        if ($row['name'] !== $entry['expected_name']) {
            throw new RuntimeException(
                "Destination ID {$destId} name mismatch: expected '{$entry['expected_name']}', found '{$row['name']}'."
            );
        }

        $insertStmt->bind_param("iss", $destId, $entry['alias'], $entry['language']);
        $insertStmt->execute();
        echo "[OK] Alias '{$entry['alias']}' -> #{$destId} ({$row['name']})\n";
    }

    $checkStmt->close();
    $insertStmt->close();
    $conn->commit();
    echo "\nMigration completed successfully.\n";
} catch (Throwable $e) {
    $conn->rollback();
    fwrite(STDERR, "[FAIL] Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
