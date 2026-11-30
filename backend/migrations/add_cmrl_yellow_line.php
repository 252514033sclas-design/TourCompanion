<?php
declare(strict_types=1);

/**
 * Migration: Add CMRL Corridor 4 Yellow Line (Operational Section: Poonamallee Bypass to Vadapalani)
 *
 * Operational Commissioning Date: October 12, 2026
 * Stations: 11 operational stations (10 new Phase II Corridor 4 stations + existing Vadapalani interchange)
 * Idempotent: Can be run multiple times safely.
 */

require_once __DIR__ . '/../config.php';

echo "=== CMRL Corridor 4 Yellow Line Migration ===\n\n";

$conn->begin_transaction();

try {
    // 1. Ensure CMRL agency exists
    $stmt = $conn->prepare("INSERT INTO transport_agencies (agency_id, agency_name, agency_url, agency_timezone, agency_phone, agency_lang, agency_email)
        VALUES ('CMRL', 'Chennai Metro Rail Limited', 'http://chennaimetrorail.org/', 'Asia/Kolkata', '1860-425-1515', 'en', 'chennaimetrorail@cmrl.in')
        ON DUPLICATE KEY UPDATE agency_name = VALUES(agency_name)");
    $stmt->execute();
    $stmt->close();
    echo "[OK] Agency CMRL verified.\n";

    // 2. Verified operational Corridor 4 stations (1-10 are new, 11 is existing Vadapalani CMRL-213)
    $stations = [
        [
            'parent_id' => 'CMRL-401',
            'child_id' => 'CMRL-401_1',
            'name' => 'POONAMALLEE BYPASS METRO',
            'lat' => 13.0480000,
            'lon' => 80.0818000
        ],
        [
            'parent_id' => 'CMRL-402',
            'child_id' => 'CMRL-402_1',
            'name' => 'POONAMALLEE BUS STAND METRO',
            'lat' => 13.0508200,
            'lon' => 80.0955000
        ],
        [
            'parent_id' => 'CMRL-403',
            'child_id' => 'CMRL-403_1',
            'name' => 'POONAMALLEE GOVERNMENT HOSPITAL METRO',
            'lat' => 13.0497800,
            'lon' => 80.1021800
        ],
        [
            'parent_id' => 'CMRL-404',
            'child_id' => 'CMRL-404_1',
            'name' => 'KARAYANCHAVADI METRO',
            'lat' => 13.0467300,
            'lon' => 80.1107100
        ],
        [
            'parent_id' => 'CMRL-405',
            'child_id' => 'CMRL-405_1',
            'name' => 'KUMANANCHAVADI METRO',
            'lat' => 13.0447600,
            'lon' => 80.1185400
        ],
        [
            'parent_id' => 'CMRL-406',
            'child_id' => 'CMRL-406_1',
            'name' => 'KATTUPAKKAM METRO',
            'lat' => 13.0420600,
            'lon' => 80.1251700
        ],
        [
            'parent_id' => 'CMRL-407',
            'child_id' => 'CMRL-407_1',
            'name' => 'IYYAPPANTHANGAL METRO',
            'lat' => 13.0383000,
            'lon' => 80.1347000
        ],
        [
            'parent_id' => 'CMRL-408',
            'child_id' => 'CMRL-408_1',
            'name' => 'THELLIYARAGARAM METRO',
            'lat' => 13.0369100,
            'lon' => 80.1417300
        ],
        [
            'parent_id' => 'CMRL-409',
            'child_id' => 'CMRL-409_1',
            'name' => 'PORUR BYPASS METRO',
            'lat' => 13.0362800,
            'lon' => 80.1501700
        ],
        [
            'parent_id' => 'CMRL-410',
            'child_id' => 'CMRL-410_1',
            'name' => 'PORUR JUNCTION METRO',
            'lat' => 13.0358700,
            'lon' => 80.1568300
        ],
    ];

    $stmtStop = $conn->prepare("INSERT INTO transport_stops (stop_id, stop_name, stop_lat, stop_lon, location_type, parent_station, zone_id, platform_code)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            stop_name = VALUES(stop_name),
            stop_lat = VALUES(stop_lat),
            stop_lon = VALUES(stop_lon),
            location_type = VALUES(location_type),
            parent_station = VALUES(parent_station),
            zone_id = VALUES(zone_id),
            platform_code = VALUES(platform_code)");

    foreach ($stations as $st) {
        // Insert parent station (location_type = 1)
        $parentLocType = 1;
        $nullParent = null;
        $zoneId = 'CMRL-C4';
        $nullPlatform = null;
        $stmtStop->bind_param("ssddisss", $st['parent_id'], $st['name'], $st['lat'], $st['lon'], $parentLocType, $nullParent, $zoneId, $nullPlatform);
        $stmtStop->execute();

        // Insert platform stop (location_type = 0)
        $childLocType = 0;
        $platformCode = '1';
        $stmtStop->bind_param("ssddisss", $st['child_id'], $st['name'], $st['lat'], $st['lon'], $childLocType, $st['parent_id'], $zoneId, $platformCode);
        $stmtStop->execute();
    }
    $stmtStop->close();
    echo "[OK] Inserted/verified 10 parent stations and 10 platform stops for Corridor 4.\n";

    // Verify Vadapalani exists
    $chk = $conn->query("SELECT stop_id FROM transport_stops WHERE stop_id = 'CMRL-213_1'");
    if (!$chk || $chk->num_rows === 0) {
        throw new Exception("Vadapalani platform stop CMRL-213_1 not found!");
    }
    echo "[OK] Existing Vadapalani platform stop CMRL-213_1 verified.\n";

    // 3. Insert Corridor 4 Yellow Line routes
    $routes = [
        [
            'id' => 'CMRL-YELLOW-C4-DN',
            'short_name' => 'Yellow Line',
            'long_name' => 'Poonamallee Bypass - Vadapalani',
            'desc' => 'Corridor 4 (Poonamallee Bypass to Vadapalani)'
        ],
        [
            'id' => 'CMRL-YELLOW-C4-UP',
            'short_name' => 'Yellow Line',
            'long_name' => 'Vadapalani - Poonamallee Bypass',
            'desc' => 'Corridor 4 (Vadapalani to Poonamallee Bypass)'
        ]
    ];

    $stmtRoute = $conn->prepare("INSERT INTO transport_routes (route_id, agency_id, route_short_name, route_long_name, route_type, route_desc, route_color, route_text_color)
        VALUES (?, 'CMRL', ?, ?, 1, ?, 'FFCC00', '000000')
        ON DUPLICATE KEY UPDATE
            agency_id = VALUES(agency_id),
            route_short_name = VALUES(route_short_name),
            route_long_name = VALUES(route_long_name),
            route_type = VALUES(route_type),
            route_desc = VALUES(route_desc),
            route_color = VALUES(route_color),
            route_text_color = VALUES(route_text_color)");

    foreach ($routes as $r) {
        $stmtRoute->bind_param("ssss", $r['id'], $r['short_name'], $r['long_name'], $r['desc']);
        $stmtRoute->execute();
    }
    $stmtRoute->close();
    echo "[OK] Inserted/verified Yellow Line routes (CMRL-YELLOW-C4-DN, CMRL-YELLOW-C4-UP).\n";

    // 4. Insert route stops
    // First clear existing route stops for these routes for idempotency
    $conn->query("DELETE FROM transport_route_stops WHERE route_id IN ('CMRL-YELLOW-C4-DN', 'CMRL-YELLOW-C4-UP')");

    $downStops = [
        'CMRL-401_1', // Poonamallee Bypass Metro
        'CMRL-402_1', // Poonamallee Bus Stand Metro
        'CMRL-403_1', // Poonamallee Government Hospital Metro
        'CMRL-404_1', // Karayanchavadi Metro
        'CMRL-405_1', // Kumananchavadi Metro
        'CMRL-406_1', // Kattupakkam Metro
        'CMRL-407_1', // Iyyappanthangal Metro
        'CMRL-408_1', // Thelliyaragaram Metro
        'CMRL-409_1', // Porur Bypass Metro
        'CMRL-410_1', // Porur Junction Metro
        'CMRL-213_1'  // Vadapalani Metro
    ];

    $upStops = array_reverse($downStops);

    $stmtRStops = $conn->prepare("INSERT INTO transport_route_stops (route_id, stop_id, direction_id, stop_sequence) VALUES (?, ?, 0, ?)");

    $seq = 1;
    $routeDn = 'CMRL-YELLOW-C4-DN';
    foreach ($downStops as $sId) {
        $stmtRStops->bind_param("ssi", $routeDn, $sId, $seq);
        $stmtRStops->execute();
        $seq++;
    }

    $seq = 1;
    $routeUp = 'CMRL-YELLOW-C4-UP';
    foreach ($upStops as $sId) {
        $stmtRStops->bind_param("ssi", $routeUp, $sId, $seq);
        $stmtRStops->execute();
        $seq++;
    }
    $stmtRStops->close();
    echo "[OK] Inserted 11 route stops for Eastbound (DN) and 11 route stops for Westbound (UP).\n";

    // 5. Insert transfers at Vadapalani interchange (check existence first for strict idempotency)
    $transfers = [
        ['CMRL-213_1', 'CMRL-213_2'],
        ['CMRL-213_2', 'CMRL-213_1']
    ];

    foreach ($transfers as $x) {
        $chk = $conn->prepare("SELECT id FROM transport_transfers WHERE from_stop_id = ? AND to_stop_id = ? AND from_route_id IS NULL AND to_route_id IS NULL");
        $chk->bind_param("ss", $x[0], $x[1]);
        $chk->execute();
        $res = $chk->get_result();
        if ($res->num_rows === 0) {
            $stmtXfer = $conn->prepare("INSERT INTO transport_transfers (from_stop_id, to_stop_id, from_route_id, to_route_id, transfer_type) VALUES (?, ?, NULL, NULL, 0)");
            $stmtXfer->bind_param("ss", $x[0], $x[1]);
            $stmtXfer->execute();
            $stmtXfer->close();
        }
        $chk->close();
    }
    echo "[OK] Inserted/verified Vadapalani platform interchange transfers (CMRL-213_1 <-> CMRL-213_2).\n";

    // 6. Insert aliases for Yellow Line stations
    $aliases = [
        ['poonamallee bypass metro', 'CMRL-401', 'Corridor 4 Yellow Line'],
        ['poonamallee bypass', 'CMRL-401', 'Corridor 4 Yellow Line'],
        ['poonamallee bus stand metro', 'CMRL-402', 'Corridor 4 Yellow Line'],
        ['poonamallee government hospital metro', 'CMRL-403', 'Corridor 4 Yellow Line'],
        ['poonamallee gh metro', 'CMRL-403', 'Corridor 4 Yellow Line'],
        ['karayanchavadi metro', 'CMRL-404', 'Corridor 4 Yellow Line'],
        ['karayanchavadi', 'CMRL-404', 'Corridor 4 Yellow Line'],
        ['kumananchavadi metro', 'CMRL-405', 'Corridor 4 Yellow Line'],
        ['kumananchavadi', 'CMRL-405', 'Corridor 4 Yellow Line'],
        ['kattupakkam metro', 'CMRL-406', 'Corridor 4 Yellow Line'],
        ['kattupakkam', 'CMRL-406', 'Corridor 4 Yellow Line'],
        ['iyyappanthangal metro', 'CMRL-407', 'Corridor 4 Yellow Line'],
        ['iyyappanthangal', 'CMRL-407', 'Corridor 4 Yellow Line'],
        ['thelliyaragaram metro', 'CMRL-408', 'Corridor 4 Yellow Line'],
        ['thelliyaragaram', 'CMRL-408', 'Corridor 4 Yellow Line'],
        ['porur bypass metro', 'CMRL-409', 'Corridor 4 Yellow Line'],
        ['porur bypass', 'CMRL-409', 'Corridor 4 Yellow Line'],
        ['porur junction metro', 'CMRL-410', 'Corridor 4 Yellow Line'],
        ['porur junction', 'CMRL-410', 'Corridor 4 Yellow Line'],
        ['porur metro', 'CMRL-410', 'Corridor 4 Yellow Line']
    ];

    $stmtAlias = $conn->prepare("INSERT INTO transport_stop_aliases (alias, stop_id, notes)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE notes = VALUES(notes)");

    foreach ($aliases as $a) {
        $stmtAlias->bind_param("sss", $a[0], $a[1], $a[2]);
        $stmtAlias->execute();
    }
    $stmtAlias->close();
    echo "[OK] Inserted/verified " . count($aliases) . " stop aliases for Yellow Line stations.\n";

    $conn->commit();
    echo "\n=== Migration successfully completed! ===\n";

} catch (Throwable $e) {
    $conn->rollback();
    echo "\n[ERROR] Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
