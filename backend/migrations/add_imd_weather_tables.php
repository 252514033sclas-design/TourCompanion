<?php
/**
 * MySQL migration for IMD RMC Chennai weather & district warnings (staging + live).
 * Additive-only: creates tables if they do not exist.
 */

if (php_sapi_name() !== 'cli' && !defined('ALLOW_MIGRATION_INCLUDE')) {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config.php';

function buildImdWeatherTableSql(string $tableName): string {
    return "CREATE TABLE IF NOT EXISTS `{$tableName}` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `station_name` VARCHAR(80) NOT NULL,
        `obs_date` DATE NOT NULL,
        `temp_max_c` DECIMAL(5,2) DEFAULT NULL,
        `temp_min_c` DECIMAL(5,2) DEFAULT NULL,
        `humidity_0830` INT DEFAULT NULL,
        `humidity_1730` INT DEFAULT NULL,
        `rainfall_mm` DECIMAL(6,2) DEFAULT NULL,
        `rainfall_text` VARCHAR(40) DEFAULT NULL,
        `forecast_text` VARCHAR(500) NOT NULL,
        `issued_at` DATETIME DEFAULT NULL,
        `source_name` VARCHAR(80) NOT NULL DEFAULT 'IMD Chennai',
        `source_url` VARCHAR(255) NOT NULL,
        `scraped_at` DATETIME NOT NULL,
        `content_hash` CHAR(64) NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_station_date` (`station_name`, `obs_date`),
        KEY `idx_obs_date` (`obs_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
}

function buildImdWarningsTableSql(string $tableName): string {
    return "CREATE TABLE IF NOT EXISTS `{$tableName}` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `district` VARCHAR(80) NOT NULL,
        `warning_type` VARCHAR(120) NOT NULL,
        `severity` VARCHAR(40) NOT NULL,
        `valid_from` DATE NOT NULL,
        `valid_to` DATE NOT NULL,
        `warning_text` VARCHAR(500) NOT NULL,
        `source_name` VARCHAR(80) NOT NULL DEFAULT 'IMD Chennai',
        `source_url` VARCHAR(255) NOT NULL,
        `scraped_at` DATETIME NOT NULL,
        `content_hash` CHAR(64) NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uniq_district_valid` (`district`, `valid_from`),
        KEY `idx_district` (`district`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
}

$ddl = [
    'imd_weather_staging' => buildImdWeatherTableSql('imd_weather_staging'),
    'imd_weather_live' => buildImdWeatherTableSql('imd_weather_live'),
    'imd_warnings_staging' => buildImdWarningsTableSql('imd_warnings_staging'),
    'imd_warnings_live' => buildImdWarningsTableSql('imd_warnings_live'),
    'scrape_runs' => "CREATE TABLE IF NOT EXISTS `scrape_runs` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `source_name` VARCHAR(80) NOT NULL,
        `status` VARCHAR(20) NOT NULL,
        `weather_rows` INT UNSIGNED NOT NULL DEFAULT 0,
        `warning_rows` INT UNSIGNED NOT NULL DEFAULT 0,
        `error_message` VARCHAR(500) DEFAULT NULL,
        `started_at` DATETIME NOT NULL,
        `finished_at` DATETIME NOT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_source_status` (`source_name`, `status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
];

foreach ($ddl as $name => $sql) {
    if (!$conn->query($sql)) {
        fwrite(STDERR, "Failed creating {$name}: " . $conn->error . "\n");
        exit(1);
    }
    echo "Verified table: {$name}\n";
}

echo "IMD weather migration complete.\n";
