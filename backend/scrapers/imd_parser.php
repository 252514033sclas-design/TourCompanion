<?php
/**
 * Untrusted HTML parser & validator for IMD RMC Chennai weather and district warnings.
 * All extracted strings are stripped of HTML, whitespace-normalized, and length-capped.
 */

declare(strict_types=1);

function imd_clean_text(?string $raw, int $maxLen = 500): string {
    if ($raw === null) {
        return '';
    }
    $decoded = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $stripped = strip_tags($decoded);
    $normalized = trim((string)preg_replace('/\s+/', ' ', $stripped));
    if (mb_strlen($normalized, 'UTF-8') > $maxLen) {
        return mb_substr($normalized, 0, $maxLen, 'UTF-8');
    }
    return $normalized;
}

function imd_parse_float(?string $raw): ?float {
    if ($raw === null) {
        return null;
    }
    $clean = trim($raw);
    if ($clean === '' || $clean === '--' || strcasecmp($clean, 'NA') === 0 || strcasecmp($clean, 'NIL') === 0) {
        return null;
    }
    if (preg_match('/(-?\d+(?:\.\d+)?)/', $clean, $m)) {
        return (float)$m[1];
    }
    return null;
}

function imd_parse_int(?string $raw): ?int {
    $val = imd_parse_float($raw);
    return $val === null ? null : (int)round($val);
}

function imd_parse_rainfall(?string $raw): array {
    $text = imd_clean_text($raw, 40);
    if ($text === '' || $text === '--' || strcasecmp($text, 'NA') === 0) {
        return ['mm' => null, 'text' => ($text !== '' ? $text : 'NA')];
    }
    if (strcasecmp($text, 'NIL') === 0) {
        return ['mm' => 0.0, 'text' => 'NIL'];
    }
    if (strcasecmp($text, 'TR') === 0 || stripos($text, 'TRACE') !== false) {
        return ['mm' => 0.1, 'text' => 'TRACE'];
    }
    if (preg_match('/(\d+(?:\.\d+)?)/', $text, $m)) {
        return ['mm' => (float)$m[1], 'text' => $text];
    }
    return ['mm' => null, 'text' => $text];
}

/**
 * Parse Todaysweather_mc.php?id=26 HTML using DOMDocument/XPath.
 */
function parse_imd_weather_html(string $html, string $sourceUrl, string $scrapedAt): array {
    if (trim($html) === '') {
        return [];
    }
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xp = new DOMXPath($dom);

    // Extract reported time e.g. "Today's Weather Report (Reported on 0830 IST)"
    $reportedTime = '08:30:00';
    $headings = $xp->query('//h1|//h2|//h3|//h4|//p');
    foreach ($headings as $h) {
        $t = imd_clean_text($h->textContent, 200);
        if (preg_match('/Reported\s+on\s+(\d{2})(\d{2})\s*IST/i', $t, $tm)) {
            $reportedTime = $tm[1] . ':' . $tm[2] . ':00';
            break;
        }
    }

    $obsDate = null;
    $rowsOut = [];
    $rows = $xp->query('//table//tr');
    foreach ($rows as $row) {
        $cells = $xp->query('./th|./td', $row);
        if ($cells->length === 0) {
            continue;
        }
        $first = imd_clean_text($cells->item(0)->textContent, 120);
        if (preg_match('/Date\s*:\s*(\d{4}-\d{2}-\d{2})/i', $first, $dm)) {
            $obsDate = $dm[1];
            continue;
        }
        if ($cells->length < 8) {
            continue;
        }
        if (stripos($first, 'CHENNAI') === false) {
            continue;
        }

        $station = imd_clean_text($first, 80);
        $tempMax = imd_parse_float($cells->item(1)->textContent);
        $tempMin = imd_parse_float($cells->item(3)->textContent);
        $rh0830 = imd_parse_int($cells->item(5)->textContent);
        $rh1730 = imd_parse_int($cells->item(6)->textContent);
        $rain = imd_parse_rainfall($cells->item(7)->textContent);

        $dateStr = $obsDate ?? date('Y-m-d', strtotime($scrapedAt));
        $issuedAt = $dateStr . ' ' . $reportedTime;

        $parts = [];
        if ($tempMax !== null) {
            $parts[] = "Max {$tempMax}°C";
        }
        if ($tempMin !== null) {
            $parts[] = "Min {$tempMin}°C";
        }
        if ($rh0830 !== null || $rh1730 !== null) {
            $rhParts = array_filter([
                $rh0830 !== null ? "{$rh0830}% (08:30)" : null,
                $rh1730 !== null ? "{$rh1730}% (17:30)" : null,
            ]);
            $parts[] = "Humidity " . implode(' / ', $rhParts);
        }
        $parts[] = "Rainfall: " . $rain['text'];
        $forecastText = imd_clean_text(implode(', ', $parts), 500);

        $hashPayload = json_encode([
            $station, $dateStr, $tempMax, $tempMin, $rh0830, $rh1730, $rain['mm'], $rain['text']
        ]);
        $rowsOut[] = [
            'station_name' => $station,
            'obs_date' => $dateStr,
            'temp_max_c' => $tempMax,
            'temp_min_c' => $tempMin,
            'humidity_0830' => $rh0830,
            'humidity_1730' => $rh1730,
            'rainfall_mm' => $rain['mm'],
            'rainfall_text' => $rain['text'],
            'forecast_text' => $forecastText,
            'issued_at' => $issuedAt,
            'source_name' => 'IMD Chennai',
            'source_url' => imd_clean_text($sourceUrl, 255),
            'scraped_at' => $scrapedAt,
            'content_hash' => hash('sha256', (string)$hashPayload),
        ];
    }

    return $rowsOut;
}

function imd_map_severity(string $color, string $text): array {
    $c = strtoupper(trim($color));
    $lower = strtolower($text);
    if ($c === '#FF0000' || strpos($lower, 'red') !== false || strpos($lower, 'extremely heavy') !== false) {
        return ['severity' => 'red', 'type' => 'Severe Weather Warning (Red)'];
    }
    if ($c === '#FFA500' || $c === '#FF9900' || strpos($lower, 'orange') !== false || strpos($lower, 'very heavy') !== false) {
        return ['severity' => 'orange', 'type' => 'Weather Alert (Orange)'];
    }
    if ($c === '#FFFF00' || strpos($lower, 'yellow') !== false || strpos($lower, 'heavy rain') !== false || strpos($lower, 'thunderstorm') !== false || strpos($lower, 'heat') !== false) {
        return ['severity' => 'yellow', 'type' => 'Weather Watch (Yellow)'];
    }
    if ($c === '#008000' || strpos($lower, 'no warning') !== false) {
        return ['severity' => 'green', 'type' => 'No Warning'];
    }
    return ['severity' => 'info', 'type' => 'District Advisory'];
}

/**
 * Parse districtwise-warning_mc.php?id=26 HTML using DOMDocument/XPath.
 * Targets Chennai and surrounding metro districts from embedded amMap JSON blocks.
 */
function parse_imd_warnings_html(string $html, string $sourceUrl, string $scrapedAt): array {
    if (trim($html) === '') {
        return [];
    }
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xp = new DOMXPath($dom);

    $targetDistricts = ['CHENNAI', 'THIRUVALLUR', 'KANCHEEPURAM', 'CHENGALPATTU'];
    $rowsOut = [];
    $seen = [];

    $scripts = $xp->query('//script');
    foreach ($scripts as $script) {
        $js = $script->textContent;
        if (stripos($js, 'CHENNAI') === false || stripos($js, 'balloonText') === false) {
            continue;
        }
        // Match individual area JSON objects containing title, color, balloonText
        if (preg_match_all('/\{\s*"title"\s*:\s*"([^"]+)"[^}]*?"color"\s*:\s*"([^"]+)"[^}]*?"balloonText"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"\s*\}/s', $js, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $district = strtoupper(imd_clean_text($m[1], 80));
                if (!in_array($district, $targetDistricts, true)) {
                    continue;
                }
                $color = imd_clean_text($m[2], 20);
                $rawBalloon = stripcslashes($m[3]);
                $cleanText = imd_clean_text($rawBalloon, 500);

                $validDate = date('Y-m-d', strtotime($scrapedAt));
                if (preg_match('/Updated\s*on\s*:?\s*(\d{4}-\d{2}-\d{2})/i', $cleanText, $dm)) {
                    $validDate = $dm[1];
                }
                // Strip trailing "Updated on:YYYY-MM-DD" from display warning text for clarity
                $displayText = imd_clean_text((string)preg_replace('/Updated\s*on\s*:?\s*\d{4}-\d{2}-\d{2}/i', '', $cleanText), 500);
                if ($displayText === '') {
                    $displayText = $cleanText;
                }

                $key = $district . '|' . $validDate;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                $mapped = imd_map_severity($color, $displayText);
                $hashPayload = json_encode([$district, $mapped['type'], $mapped['severity'], $validDate, $displayText]);
                $rowsOut[] = [
                    'district' => $district,
                    'warning_type' => imd_clean_text($mapped['type'], 120),
                    'severity' => imd_clean_text($mapped['severity'], 40),
                    'valid_from' => $validDate,
                    'valid_to' => $validDate,
                    'warning_text' => $displayText,
                    'source_name' => 'IMD Chennai',
                    'source_url' => imd_clean_text($sourceUrl, 255),
                    'scraped_at' => $scrapedAt,
                    'content_hash' => hash('sha256', (string)$hashPayload),
                ];
            }
        }
    }

    return $rowsOut;
}

function imd_is_sane_date(string $dateStr, string $refDate): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
        return false;
    }
    $ts = strtotime($dateStr);
    $refTs = strtotime(substr($refDate, 0, 10));
    if ($ts === false || $refTs === false) {
        return false;
    }
    // Reject dates older than 14 days or more than 3 days in the future
    return ($ts >= $refTs - 14 * 86400) && ($ts <= $refTs + 3 * 86400);
}

function validate_imd_weather_rows(array $rows, ?string $refDate = null): array {
    $errors = [];
    $ref = $refDate ?? date('Y-m-d');
    if (count($rows) === 0) {
        return ['valid' => false, 'errors' => ['No Chennai weather rows parsed']];
    }
    foreach ($rows as $idx => $r) {
        $station = $r['station_name'] ?? "row#{$idx}";
        if (!imd_is_sane_date((string)($r['obs_date'] ?? ''), $ref)) {
            $errors[] = "{$station}: invalid or stale obs_date '{$r['obs_date']}'";
        }
        $tmax = $r['temp_max_c'] ?? null;
        $tmin = $r['temp_min_c'] ?? null;
        if ($tmax !== null && ($tmax < 15.0 || $tmax > 50.0)) {
            $errors[] = "{$station}: implausible temp_max_c {$tmax}";
        }
        if ($tmin !== null && ($tmin < 10.0 || $tmin > 40.0)) {
            $errors[] = "{$station}: implausible temp_min_c {$tmin}";
        }
        if ($tmax !== null && $tmin !== null && $tmin > $tmax) {
            $errors[] = "{$station}: temp_min_c ({$tmin}) > temp_max_c ({$tmax})";
        }
        foreach (['humidity_0830', 'humidity_1730'] as $hk) {
            $hv = $r[$hk] ?? null;
            if ($hv !== null && ($hv < 0 || $hv > 100)) {
                $errors[] = "{$station}: implausible {$hk} {$hv}";
            }
        }
        $rainMm = $r['rainfall_mm'] ?? null;
        if ($rainMm !== null && ($rainMm < 0.0 || $rainMm > 1000.0)) {
            $errors[] = "{$station}: implausible rainfall_mm {$rainMm}";
        }
        if (trim((string)($r['forecast_text'] ?? '')) === '') {
            $errors[] = "{$station}: empty forecast_text";
        }
    }
    return ['valid' => count($errors) === 0, 'errors' => $errors];
}

function validate_imd_warning_rows(array $rows, ?string $refDate = null): array {
    $errors = [];
    $ref = $refDate ?? date('Y-m-d');
    if (count($rows) === 0) {
        return ['valid' => false, 'errors' => ['No Chennai/metro district warning rows parsed']];
    }
    $hasChennai = false;
    foreach ($rows as $idx => $r) {
        $dist = (string)($r['district'] ?? '');
        if ($dist === 'CHENNAI') {
            $hasChennai = true;
        }
        if (!imd_is_sane_date((string)($r['valid_from'] ?? ''), $ref) || !imd_is_sane_date((string)($r['valid_to'] ?? ''), $ref)) {
            $errors[] = "{$dist}: invalid valid_from/valid_to date";
        } elseif (strtotime((string)$r['valid_from']) > strtotime((string)$r['valid_to'])) {
            $errors[] = "{$dist}: valid_from > valid_to";
        }
        if (trim((string)($r['warning_text'] ?? '')) === '') {
            $errors[] = "{$dist}: empty warning_text";
        }
    }
    if (!$hasChennai) {
        $errors[] = 'Missing required CHENNAI district warning row';
    }
    return ['valid' => count($errors) === 0, 'errors' => $errors];
}
