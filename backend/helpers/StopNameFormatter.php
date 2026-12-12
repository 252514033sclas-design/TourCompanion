<?php
declare(strict_types=1);

/**
 * Normalizes GTFS/MySQL stop & station display names consistently on API output
 * (mirrors Android NameFormatter.kt without altering raw GTFS tables).
 */
final class StopNameFormatter
{
    private const ACRONYMS = [
        'lic' => 'LIC',
        'ag-dms' => 'AG-DMS',
        'ag' => 'AG',
        'dms' => 'DMS',
        'cmbt' => 'CMBT',
        'mgr' => 'MGR',
        'cmrl' => 'CMRL',
        'mtc' => 'MTC',
        'mrts' => 'MRTS',
        'us' => 'US',
        'eb' => 'EB',
        'it' => 'IT',
        'tn' => 'TN',
        'omr' => 'OMR',
        'ecr' => 'ECR',
        'sims' => 'SIMS',
        'iit' => 'IIT',
        'iiit' => 'IIIT',
        'nift' => 'NIFT',
        'tcs' => 'TCS',
        'sbi' => 'SBI',
        'rbi' => 'RBI',
        'tv' => 'TV',
        'ac' => 'AC',
        'id' => 'ID',
        'esi' => 'ESI',
    ];

    private const MINOR_WORDS = ['or', 'of', 'and', 'at', 'in', 'the', 'to'];

    public static function clean(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }
        $s = trim(preg_replace('/\s+/', ' ', $raw) ?? $raw);
        if ($s === '') {
            return '';
        }

        // Preserve trailing parenthetical distance annotations like "(~164 m straight-line)"
        $suffix = '';
        if (preg_match('/^(.*?)(\s*\(~?[^)]*\).*)$/', $s, $m)) {
            $s = trim($m[1]);
            $suffix = $m[2];
        }

        // Skip status sentences
        if (preg_match('/^No (metro station|bus stop) within/i', $s)) {
            return $s . $suffix;
        }

        // Trim trailing digits attached directly to letters (e.g., "Besantgarden1" -> "Besantgarden")
        $s = preg_replace('/(?<=[A-Za-z])\d+$/', '', $s) ?? $s;
        $s = str_replace(['B.S', 'B.s', 'Mt Road'], ['Bus Stand', 'Bus Stand', 'Mount Road'], $s);

        $letters = preg_replace('/[^A-Za-z]/', '', $s) ?? '';
        $isAllUpper = $letters !== '' && $letters === strtoupper($letters);

        $words = explode(' ', $s);
        $out = [];
        foreach ($words as $idx => $word) {
            if ($word === '') {
                continue;
            }
            $lower = strtolower($word);
            if (isset(self::ACRONYMS[$lower])) {
                $out[] = self::ACRONYMS[$lower];
                continue;
            }
            // Handle hyphenated acronyms like "Ag-Dms" or "T-Nagar"
            if (strpos($word, '-') !== false) {
                $parts = explode('-', $word);
                $rebuilt = [];
                foreach ($parts as $p) {
                    $pl = strtolower($p);
                    if (isset(self::ACRONYMS[$pl])) {
                        $rebuilt[] = self::ACRONYMS[$pl];
                    } elseif ($isAllUpper) {
                        $rebuilt[] = ucfirst($pl);
                    } else {
                        $rebuilt[] = $p;
                    }
                }
                $out[] = implode('-', $rebuilt);
                continue;
            }
            if ($idx > 0 && in_array($lower, self::MINOR_WORDS, true)) {
                $out[] = $lower;
                continue;
            }
            // Preserve short route/code words with digits (e.g., "17D", "21G")
            if (preg_match('/\d/', $word) && strlen($word) <= 4) {
                $out[] = strtoupper($word);
                continue;
            }
            if ($isAllUpper) {
                $out[] = mb_convert_case($word, MB_CASE_TITLE, 'UTF-8');
            } else {
                $out[] = $word;
            }
        }

        return trim(implode(' ', $out)) . $suffix;
    }
}
