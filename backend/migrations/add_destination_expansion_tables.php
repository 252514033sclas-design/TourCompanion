<?php
declare(strict_types=1);

/**
 * Additive schema migration for destination expansion (Phases 1-5).
 * Safe to re-run (idempotent). Does NOT modify any existing verified rows' data.
 */

require_once __DIR__ . '/../config.php';

function column_exists(mysqli $conn, string $table, string $column): bool {
    $res = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE '" . $conn->real_escape_string($column) . "'");
    return $res !== false && $res->num_rows > 0;
}

$alters = [
    'verification_level' => "ALTER TABLE destinations ADD COLUMN verification_level ENUM('verified','collected') NOT NULL DEFAULT 'verified' AFTER is_active",
    'timings_status'     => "ALTER TABLE destinations ADD COLUMN timings_status ENUM('verified','not_verified') NOT NULL DEFAULT 'verified' AFTER verification_level",
    'entry_fee_status'   => "ALTER TABLE destinations ADD COLUMN entry_fee_status ENUM('verified','not_verified') NOT NULL DEFAULT 'verified' AFTER timings_status",
    'overview_source'    => "ALTER TABLE destinations ADD COLUMN overview_source VARCHAR(120) NULL DEFAULT NULL AFTER entry_fee_status",
    'overview_licence'   => "ALTER TABLE destinations ADD COLUMN overview_licence VARCHAR(120) NULL DEFAULT NULL AFTER overview_source",
];

foreach ($alters as $col => $sql) {
    if (!column_exists($conn, 'destinations', $col)) {
        if (!$conn->query($sql)) {
            fwrite(STDERR, "Failed adding column {$col}: {$conn->error}\n");
            exit(1);
        }
        echo "Added column destinations.{$col}\n";
    }
}

$tables = [
    "CREATE TABLE IF NOT EXISTS candidate_destinations_staging (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        qid VARCHAR(32) NOT NULL,
        en_label VARCHAR(180) NOT NULL,
        ta_label VARCHAR(180) NULL DEFAULT NULL,
        hi_label VARCHAR(180) NULL DEFAULT NULL,
        description TEXT NULL,
        latitude DECIMAL(10,7) NOT NULL,
        longitude DECIMAL(10,7) NOT NULL,
        category VARCHAR(80) NOT NULL,
        sitelinks INT UNSIGNED NOT NULL DEFAULT 0,
        has_wikipedia TINYINT(1) NOT NULL DEFAULT 0,
        has_wikivoyage TINYINT(1) NOT NULL DEFAULT 0,
        area VARCHAR(120) NULL DEFAULT NULL,
        district VARCHAR(120) NOT NULL DEFAULT 'Chennai',
        source_url VARCHAR(500) NOT NULL,
        score DECIMAL(6,2) NOT NULL DEFAULT 0.00,
        is_duplicate TINYINT(1) NOT NULL DEFAULT 0,
        duplicate_of_id INT UNSIGNED NULL DEFAULT NULL,
        duplicate_reason VARCHAR(255) NULL DEFAULT NULL,
        approval_status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        promoted_destination_id INT UNSIGNED NULL DEFAULT NULL,
        fetched_at DATETIME NOT NULL,
        UNIQUE KEY uniq_candidate_qid (qid),
        INDEX idx_candidate_score (score),
        INDEX idx_candidate_status (approval_status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS destination_nearby_malls (
        destination_id INT UNSIGNED NOT NULL,
        mall_destination_id INT UNSIGNED NOT NULL,
        mall_name VARCHAR(150) NOT NULL,
        distance_km DECIMAL(6,2) NOT NULL,
        rank_order TINYINT UNSIGNED NOT NULL,
        computed_at DATETIME NOT NULL,
        PRIMARY KEY (destination_id, rank_order),
        INDEX idx_mall_dest (mall_destination_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

    "CREATE TABLE IF NOT EXISTS destination_expansion_audit (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        qid VARCHAR(32) NULL DEFAULT NULL,
        destination_id INT UNSIGNED NOT NULL,
        action VARCHAR(40) NOT NULL,
        actor VARCHAR(120) NOT NULL,
        source_url VARCHAR(500) NULL DEFAULT NULL,
        details_json TEXT NULL,
        created_at DATETIME NOT NULL,
        INDEX idx_audit_dest (destination_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];

foreach ($tables as $sql) {
    if (!$conn->query($sql)) {
        fwrite(STDERR, "Failed creating table: {$conn->error}\n");
        exit(1);
    }
}

echo "Migration add_destination_expansion_tables complete.\n";
