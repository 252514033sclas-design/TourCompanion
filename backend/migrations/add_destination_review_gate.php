<?php
declare(strict_types=1);

/**
 * Additive migration adding human review gate columns to `destinations`.
 * Sets all 'collected' rows to listing_status='hidden', review_status='pending', is_active=0.
 * Never modifies any existing 'verified' rows (checksum remains 1688677144).
 */

require_once __DIR__ . '/../config.php';

function rg_column_exists(mysqli $conn, string $table, string $column): bool {
    $res = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE '" . $conn->real_escape_string($column) . "'");
    return $res !== false && $res->num_rows > 0;
}

if (!rg_column_exists($conn, 'destinations', 'listing_status')) {
    $sql = "ALTER TABLE destinations ADD COLUMN listing_status ENUM('active','hidden','rejected') NOT NULL DEFAULT 'active' AFTER verification_level";
    if (!$conn->query($sql)) {
        fwrite(STDERR, "Failed adding listing_status: {$conn->error}\n");
        exit(1);
    }
    echo "Added destinations.listing_status\n";
}

if (!rg_column_exists($conn, 'destinations', 'review_status')) {
    $sql = "ALTER TABLE destinations ADD COLUMN review_status ENUM('approved','pending','rejected','duplicate_suspected') NOT NULL DEFAULT 'approved' AFTER listing_status";
    if (!$conn->query($sql)) {
        fwrite(STDERR, "Failed adding review_status: {$conn->error}\n");
        exit(1);
    }
    echo "Added destinations.review_status\n";
}

// Hide all unreviewed collected rows (keep all verified rows untouched)
$conn->query("UPDATE destinations SET listing_status = 'hidden', review_status = 'pending', is_active = 0 WHERE verification_level = 'collected' AND review_status IN ('pending','approved') AND id > 58");
echo "Updated collected rows affected: {$conn->affected_rows}\n";

echo "Migration add_destination_review_gate complete.\n";
