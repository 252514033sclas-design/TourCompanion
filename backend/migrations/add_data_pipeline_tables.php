<?php
/**
 * Additive MySQL migration for Phase A-E data collection pipeline tables.
 */

if (php_sapi_name() !== 'cli' && !defined('ALLOW_MIGRATION_INCLUDE')) {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config.php';

$statements = [
    "sources" => "CREATE TABLE IF NOT EXISTS `sources` (
        `source_id` VARCHAR(64) NOT NULL,
        `name` VARCHAR(120) NOT NULL,
        `owner` VARCHAR(120) NOT NULL,
        `url` VARCHAR(255) NOT NULL,
        `licence_name` VARCHAR(80) NOT NULL,
        `licence_url` VARCHAR(255) DEFAULT NULL,
        `attribution_text` VARCHAR(255) NOT NULL,
        `robots_result` VARCHAR(255) NOT NULL,
        `terms_checked_on` DATE NOT NULL,
        `terms_notes` VARCHAR(500) NOT NULL,
        `is_allowed` TINYINT(1) NOT NULL DEFAULT 1,
        `updated_at` DATETIME DEFAULT NULL,
        PRIMARY KEY (`source_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

    "destination_source_checks_staging" => "CREATE TABLE IF NOT EXISTS `destination_source_checks_staging` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `destination_id` INT NOT NULL,
        `destination_name` VARCHAR(160) NOT NULL,
        `tamil_name` VARCHAR(200) DEFAULT NULL,
        `hindi_name` VARCHAR(200) DEFAULT NULL,
        `lat` DECIMAL(10,7) DEFAULT NULL,
        `lon` DECIMAL(10,7) DEFAULT NULL,
        `stored_lat` DECIMAL(10,7) DEFAULT NULL,
        `stored_lon` DECIMAL(10,7) DEFAULT NULL,
        `distance_m` INT DEFAULT NULL,
        `category` VARCHAR(120) DEFAULT NULL,
        `osm_id` VARCHAR(64) DEFAULT NULL,
        `wikidata_qid` VARCHAR(32) DEFAULT NULL,
        `coord_flagged` TINYINT(1) NOT NULL DEFAULT 0,
        `diff_summary` VARCHAR(500) NOT NULL,
        `source_url` VARCHAR(255) NOT NULL,
        `licence` VARCHAR(80) NOT NULL,
        `attribution` VARCHAR(255) NOT NULL,
        `fetched_at` DATETIME NOT NULL,
        `verified_on` DATE DEFAULT NULL,
        `content_hash` CHAR(64) NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_dest_id` (`destination_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

    "destination_source_checks" => "CREATE TABLE IF NOT EXISTS `destination_source_checks` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `destination_id` INT NOT NULL,
        `destination_name` VARCHAR(160) NOT NULL,
        `tamil_name` VARCHAR(200) DEFAULT NULL,
        `hindi_name` VARCHAR(200) DEFAULT NULL,
        `lat` DECIMAL(10,7) DEFAULT NULL,
        `lon` DECIMAL(10,7) DEFAULT NULL,
        `stored_lat` DECIMAL(10,7) DEFAULT NULL,
        `stored_lon` DECIMAL(10,7) DEFAULT NULL,
        `distance_m` INT DEFAULT NULL,
        `category` VARCHAR(120) DEFAULT NULL,
        `osm_id` VARCHAR(64) DEFAULT NULL,
        `wikidata_qid` VARCHAR(32) DEFAULT NULL,
        `coord_flagged` TINYINT(1) NOT NULL DEFAULT 0,
        `diff_summary` VARCHAR(500) NOT NULL,
        `source_url` VARCHAR(255) NOT NULL,
        `licence` VARCHAR(80) NOT NULL,
        `attribution` VARCHAR(255) NOT NULL,
        `fetched_at` DATETIME NOT NULL,
        `verified_on` DATE DEFAULT NULL,
        `content_hash` CHAR(64) NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_dest_id` (`destination_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

    "destination_notes_staging" => "CREATE TABLE IF NOT EXISTS `destination_notes_staging` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `destination_id` INT DEFAULT NULL,
        `destination_name` VARCHAR(160) NOT NULL,
        `note_type` VARCHAR(40) NOT NULL,
        `note_text` TEXT NOT NULL,
        `source_name` VARCHAR(80) NOT NULL,
        `source_url` VARCHAR(255) NOT NULL,
        `licence` VARCHAR(80) NOT NULL,
        `attribution` VARCHAR(255) NOT NULL,
        `fetched_at` DATETIME NOT NULL,
        `content_hash` CHAR(64) NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_dest_note` (`destination_name`, `note_type`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

    "destination_notes" => "CREATE TABLE IF NOT EXISTS `destination_notes` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `destination_id` INT DEFAULT NULL,
        `destination_name` VARCHAR(160) NOT NULL,
        `note_type` VARCHAR(40) NOT NULL,
        `note_text` TEXT NOT NULL,
        `source_name` VARCHAR(80) NOT NULL,
        `source_url` VARCHAR(255) NOT NULL,
        `licence` VARCHAR(80) NOT NULL,
        `attribution` VARCHAR(255) NOT NULL,
        `fetched_at` DATETIME NOT NULL,
        `content_hash` CHAR(64) NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_dest_note` (`destination_name`, `note_type`),
        KEY `idx_dest_id` (`destination_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

    "transport_verification_staging" => "CREATE TABLE IF NOT EXISTS `transport_verification_staging` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `route_short_name` VARCHAR(50) NOT NULL,
        `our_data` VARCHAR(500) NOT NULL,
        `official_data` VARCHAR(500) NOT NULL,
        `is_match` TINYINT(1) NOT NULL DEFAULT 0,
        `checked_on` DATETIME NOT NULL,
        `source_name` VARCHAR(80) NOT NULL,
        `source_url` VARCHAR(255) NOT NULL,
        `content_hash` CHAR(64) NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_route` (`route_short_name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

    "transport_verification" => "CREATE TABLE IF NOT EXISTS `transport_verification` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `route_short_name` VARCHAR(50) NOT NULL,
        `our_data` VARCHAR(500) NOT NULL,
        `official_data` VARCHAR(500) NOT NULL,
        `is_match` TINYINT(1) NOT NULL DEFAULT 0,
        `checked_on` DATETIME NOT NULL,
        `source_name` VARCHAR(80) NOT NULL,
        `source_url` VARCHAR(255) NOT NULL,
        `content_hash` CHAR(64) NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_route` (`route_short_name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",

    "destination_approval_audit" => "CREATE TABLE IF NOT EXISTS `destination_approval_audit` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `staging_id` INT UNSIGNED NOT NULL,
        `destination_id` INT NOT NULL,
        `action` VARCHAR(20) NOT NULL,
        `approved_by_user_id` INT UNSIGNED NOT NULL,
        `approved_by_name` VARCHAR(100) NOT NULL,
        `source_id` VARCHAR(64) NOT NULL DEFAULT 'wikidata_destinations',
        `source_url` VARCHAR(255) NOT NULL,
        `old_values_json` TEXT NOT NULL,
        `new_values_json` TEXT NOT NULL,
        `applied_fields` VARCHAR(255) NOT NULL,
        `review_note` VARCHAR(255) DEFAULT NULL,
        `created_at` DATETIME NOT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_dest_audit` (`destination_id`),
        KEY `idx_staging_audit` (`staging_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
];

foreach ($statements as $name => $sql) {
    if (!$conn->query($sql)) {
        fwrite(STDERR, "Failed creating {$name}: " . $conn->error . "\n");
        exit(1);
    }
    echo "Verified table: {$name}\n";
}

// Additive review columns for destination_source_checks_staging & destination_source_checks
$reviewColumns = [
    'wikidata_english_label' => "VARCHAR(200) DEFAULT NULL AFTER `destination_name`",
    'validation_result'      => "VARCHAR(255) NOT NULL DEFAULT 'VALID' AFTER `diff_summary`",
    'approval_status'        => "VARCHAR(32) NOT NULL DEFAULT 'pending_review' AFTER `verified_on`",
    'match_confidence'       => "VARCHAR(32) NOT NULL DEFAULT 'high' AFTER `approval_status`",
];

foreach (['destination_source_checks_staging', 'destination_source_checks'] as $tbl) {
    foreach ($reviewColumns as $col => $def) {
        $chk = $conn->query("SHOW COLUMNS FROM `{$tbl}` LIKE '{$col}'");
        if ($chk && $chk->num_rows === 0) {
            if (!$conn->query("ALTER TABLE `{$tbl}` ADD COLUMN `{$col}` {$def}")) {
                fwrite(STDERR, "Failed adding {$col} to {$tbl}: " . $conn->error . "\n");
                exit(1);
            }
            echo "Added column {$tbl}.{$col}\n";
        }
    }
}

// Additive is_admin column on users (default 0)
$uChk = $conn->query("SHOW COLUMNS FROM `users` LIKE 'is_admin'");
if ($uChk && $uChk->num_rows === 0) {
    if (!$conn->query("ALTER TABLE `users` ADD COLUMN `is_admin` TINYINT(1) NOT NULL DEFAULT 0 AFTER `language`")) {
        fwrite(STDERR, "Failed adding users.is_admin: " . $conn->error . "\n");
        exit(1);
    }
    echo "Added column users.is_admin\n";
}

// Additive licence_status column on sources
$sChk = $conn->query("SHOW COLUMNS FROM `sources` LIKE 'licence_status'");
if ($sChk && $sChk->num_rows === 0) {
    if (!$conn->query("ALTER TABLE `sources` ADD COLUMN `licence_status` VARCHAR(80) NOT NULL DEFAULT 'verified' AFTER `licence_name`")) {
        fwrite(STDERR, "Failed adding sources.licence_status: " . $conn->error . "\n");
        exit(1);
    }
    echo "Added column sources.licence_status\n";
}

echo "Data pipeline migration complete.\n";
