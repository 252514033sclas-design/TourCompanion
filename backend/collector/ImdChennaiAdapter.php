<?php
declare(strict_types=1);

require_once __DIR__ . '/CollectorInterface.php';
require_once __DIR__ . '/CollectorRunner.php';
require_once __DIR__ . '/../scrapers/imd_parser.php';

class ImdChennaiAdapter implements SourceAdapterInterface {
    private const WEATHER_URL = 'https://mausam.imd.gov.in/imd_latest/contents/Todaysweather_mc.php?id=26';
    private const WARNING_URL = 'https://mausam.imd.gov.in/imd_latest/contents/districtwise-warning_mc.php?id=26';

    public function getSourceId(): string {
        return 'imd_chennai';
    }

    public function getSourceMeta(): array {
        return [
            'source_id' => 'imd_chennai',
            'name' => 'IMD Chennai',
            'owner' => 'Regional Meteorological Centre, Chennai (IMD / MoES)',
            'url' => 'https://mausam.imd.gov.in/chennai/',
            'licence_name' => 'No licence stated - public information, attribution given',
            'licence_status' => 'no_open_licence',
            'licence_url' => 'https://mausam.imd.gov.in/chennai/disclaimer.php',
            'attribution_text' => 'Updated <date/time> - Source: IMD Chennai',
            'robots_result' => 'HTTP 404 (no Disallow directives)',
            'terms_checked_on' => date('Y-m-d'),
            'terms_notes' => 'Disclaimer allows public informational viewing; polite >=3s delay and caching applied.',
            'is_allowed' => 1,
        ];
    }

    public function fetch(): array {
        $weatherHtml = collector_http_get(self::WEATHER_URL, 15, 3);
        if ($weatherHtml === null) {
            throw new RuntimeException('Failed to fetch IMD weather page');
        }
        collector_save_snapshot('imd_weather', 'html', $weatherHtml);

        // Polite >= 3s delay between requests
        sleep(3);

        $warningHtml = collector_http_get(self::WARNING_URL, 15, 3);
        if ($warningHtml === null) {
            throw new RuntimeException('Failed to fetch IMD warning page');
        }
        collector_save_snapshot('imd_warning', 'html', $warningHtml);

        return ['weather_html' => $weatherHtml, 'warning_html' => $warningHtml];
    }

    public function extract(array $raw): array {
        $scrapedAt = date('Y-m-d H:i:s');
        return [
            'weather' => parse_imd_weather_html($raw['weather_html'] ?? '', self::WEATHER_URL, $scrapedAt),
            'warnings' => parse_imd_warnings_html($raw['warning_html'] ?? '', self::WARNING_URL, $scrapedAt),
        ];
    }

    public function normalize(array $extracted): array {
        return $extracted;
    }

    public function validate(array $normalized): array {
        $refDate = date('Y-m-d');
        $wVal = validate_imd_weather_rows($normalized['weather'] ?? [], $refDate);
        $warnVal = validate_imd_warning_rows($normalized['warnings'] ?? [], $refDate);
        $errors = array_merge($wVal['errors'], $warnVal['errors']);
        return ['valid' => count($errors) === 0, 'errors' => $errors];
    }

    public function toStaging(mysqli $conn, array $normalized): array {
        $conn->query("TRUNCATE TABLE imd_weather_staging");
        $conn->query("TRUNCATE TABLE imd_warnings_staging");

        $wStmt = $conn->prepare(
            "INSERT INTO imd_weather_staging
             (station_name, obs_date, temp_max_c, temp_min_c, humidity_0830, humidity_1730, rainfall_mm, rainfall_text, forecast_text, issued_at, source_name, source_url, scraped_at, content_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($normalized['weather'] as $r) {
            $wStmt->bind_param(
                'ssddiidsssssss',
                $r['station_name'], $r['obs_date'], $r['temp_max_c'], $r['temp_min_c'],
                $r['humidity_0830'], $r['humidity_1730'], $r['rainfall_mm'], $r['rainfall_text'],
                $r['forecast_text'], $r['issued_at'], $r['source_name'], $r['source_url'],
                $r['scraped_at'], $r['content_hash']
            );
            $wStmt->execute();
        }
        $wStmt->close();

        $warnStmt = $conn->prepare(
            "INSERT INTO imd_warnings_staging
             (district, warning_type, severity, valid_from, valid_to, warning_text, source_name, source_url, scraped_at, content_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($normalized['warnings'] as $r) {
            $warnStmt->bind_param(
                'ssssssssss',
                $r['district'], $r['warning_type'], $r['severity'], $r['valid_from'],
                $r['valid_to'], $r['warning_text'], $r['source_name'], $r['source_url'],
                $r['scraped_at'], $r['content_hash']
            );
            $warnStmt->execute();
        }
        $warnStmt->close();

        // Compute diff between staging and live hashes
        $changedWeather = 0;
        $res = $conn->query(
            "SELECT COUNT(*) AS c FROM imd_weather_staging s
             LEFT JOIN imd_weather_live l ON s.station_name = l.station_name AND s.obs_date = l.obs_date
             WHERE l.content_hash IS NULL OR l.content_hash <> s.content_hash"
        );
        if ($res) $changedWeather = (int)($res->fetch_assoc()['c'] ?? 0);

        return [
            'weather_staged' => count($normalized['weather']),
            'warnings_staged' => count($normalized['warnings']),
            'weather_changed_vs_live' => $changedWeather,
        ];
    }

    public function publish(mysqli $conn, array $normalized): int {
        $conn->begin_transaction();
        try {
            $conn->query("DELETE FROM imd_weather_live");
            $conn->query(
                "INSERT INTO imd_weather_live
                 (station_name, obs_date, temp_max_c, temp_min_c, humidity_0830, humidity_1730, rainfall_mm, rainfall_text, forecast_text, issued_at, source_name, source_url, scraped_at, content_hash)
                 SELECT station_name, obs_date, temp_max_c, temp_min_c, humidity_0830, humidity_1730, rainfall_mm, rainfall_text, forecast_text, issued_at, source_name, source_url, scraped_at, content_hash
                 FROM imd_weather_staging"
            );
            $conn->query("DELETE FROM imd_warnings_live");
            $conn->query(
                "INSERT INTO imd_warnings_live
                 (district, warning_type, severity, valid_from, valid_to, warning_text, source_name, source_url, scraped_at, content_hash)
                 SELECT district, warning_type, severity, valid_from, valid_to, warning_text, source_name, source_url, scraped_at, content_hash
                 FROM imd_warnings_staging"
            );
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
        return count($normalized['weather']) + count($normalized['warnings']);
    }
}
