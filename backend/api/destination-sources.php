<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth_token.php';
require_once __DIR__ . '/../collector/WikidataDestinationAdapter.php';

function dsrc_clean(?string $s, int $max = 1000): string {
    if ($s === null) return '';
    $c = trim((string)preg_replace('/\s+/', ' ', strip_tags($s)));
    return mb_substr($c, 0, $max, 'UTF-8');
}

/**
 * Public read-only destination sources endpoint.
 * Visibility gating: Tamil/Hindi names are exposed ONLY from approved records.
 */
function get_destination_sources_payload(mysqli $conn, ?int $destId = null, ?string $query = null): array {
    $checks = [];
    if ($destId !== null && $destId > 0) {
        $stmt = $conn->prepare(
            "SELECT destination_id, destination_name, wikidata_english_label, tamil_name, hindi_name, lat, lon, stored_lat, stored_lon,
                    distance_m, category, osm_id, wikidata_qid, coord_flagged, diff_summary, validation_result,
                    source_url, licence, attribution, fetched_at, verified_on, approval_status, match_confidence
             FROM destination_source_checks
             WHERE destination_id = ? AND approval_status = 'approved'
             LIMIT 1"
        );
        $stmt->bind_param('i', $destId);
    } elseif ($query !== null && trim($query) !== '') {
        $like = '%' . trim($query) . '%';
        $stmt = $conn->prepare(
            "SELECT destination_id, destination_name, wikidata_english_label, tamil_name, hindi_name, lat, lon, stored_lat, stored_lon,
                    distance_m, category, osm_id, wikidata_qid, coord_flagged, diff_summary, validation_result,
                    source_url, licence, attribution, fetched_at, verified_on, approval_status, match_confidence
             FROM destination_source_checks
             WHERE destination_name LIKE ? AND approval_status = 'approved'
             ORDER BY destination_id ASC
             LIMIT 20"
        );
        $stmt->bind_param('s', $like);
    } else {
        $stmt = $conn->prepare(
            "SELECT destination_id, destination_name, wikidata_english_label, tamil_name, hindi_name, lat, lon, stored_lat, stored_lon,
                    distance_m, category, osm_id, wikidata_qid, coord_flagged, diff_summary, validation_result,
                    source_url, licence, attribution, fetched_at, verified_on, approval_status, match_confidence
             FROM destination_source_checks
             WHERE approval_status = 'approved'
             ORDER BY destination_id ASC
             LIMIT 60"
        );
    }

    if ($stmt && $stmt->execute()) {
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $row['destination_name'] = dsrc_clean($row['destination_name'], 160);
            $row['tamil_name'] = $row['tamil_name'] !== null ? dsrc_clean($row['tamil_name'], 200) : null;
            $row['hindi_name'] = $row['hindi_name'] !== null ? dsrc_clean($row['hindi_name'], 200) : null;
            $row['attribution'] = dsrc_clean($row['attribution'], 255);
            $row['licence'] = dsrc_clean($row['licence'], 80);
            $checks[] = $row;
        }
        $stmt->close();
    }

    $notes = [];
    $nStmt = $conn->prepare(
        "SELECT destination_id, destination_name, note_type, note_text, source_name, source_url, licence, attribution, fetched_at
         FROM destination_notes
         ORDER BY FIELD(note_type, 'best_time', 'how_to_reach', 'things_to_do', 'safety'), id ASC
         LIMIT 20"
    );
    if ($nStmt && $nStmt->execute()) {
        $res = $nStmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $row['destination_name'] = dsrc_clean($row['destination_name'], 160);
            $row['note_type'] = dsrc_clean($row['note_type'], 40);
            $row['note_text'] = dsrc_clean($row['note_text'], 1000);
            $row['source_name'] = dsrc_clean($row['source_name'], 80);
            $row['licence'] = dsrc_clean($row['licence'], 80);
            $row['attribution'] = dsrc_clean($row['attribution'], 255);
            $notes[] = $row;
        }
        $nStmt->close();
    }

    return [
        'status' => 'success',
        'destination_checks' => $checks,
        'notes' => $notes,
    ];
}

function format_staged_review_row(array $r): array {
    $exTa = $r['existing_name_ta'] !== null ? dsrc_clean($r['existing_name_ta'], 150) : null;
    $exHi = $r['existing_name_hi'] !== null ? dsrc_clean($r['existing_name_hi'], 150) : null;
    $propTa = $r['tamil_name'] !== null ? dsrc_clean($r['tamil_name'], 200) : null;
    $propHi = $r['hindi_name'] !== null ? dsrc_clean($r['hindi_name'], 200) : null;

    return [
        'staging_id' => (int)$r['id'],
        'destination_id' => (int)$r['destination_id'],
        'destination_name' => dsrc_clean($r['destination_name'], 160),
        'source_name' => 'Wikidata',
        'source_url' => dsrc_clean($r['source_url'], 255),
        'licence' => dsrc_clean($r['licence'], 80),
        'attribution' => dsrc_clean($r['attribution'], 255),
        'fetched_at' => $r['fetched_at'],
        'verified_on' => $r['verified_on'],
        'validation_result' => dsrc_clean($r['validation_result'], 255),
        'match_confidence' => dsrc_clean($r['match_confidence'], 32),
        'distance_m' => $r['distance_m'] !== null ? (int)$r['distance_m'] : null,
        'coord_flagged' => (int)$r['coord_flagged'],
        'approval_status' => dsrc_clean($r['approval_status'], 32),
        'diff_summary' => dsrc_clean($r['diff_summary'], 500),
        'name_ta_conflict' => ($exTa !== null && $exTa !== '' && $propTa !== null && $propTa !== '' && $exTa !== $propTa),
        'name_hi_conflict' => ($exHi !== null && $exHi !== '' && $propHi !== null && $propHi !== '' && $exHi !== $propHi),
        'existing' => [
            'name' => dsrc_clean($r['existing_name'] ?? $r['destination_name'], 150),
            'name_ta' => $exTa,
            'name_hi' => $exHi,
            'latitude' => $r['existing_lat'] !== null ? (float)$r['existing_lat'] : null,
            'longitude' => $r['existing_lon'] !== null ? (float)$r['existing_lon'] : null,
            'source_url' => $r['existing_source_url'] !== null ? dsrc_clean($r['existing_source_url'], 500) : null,
            'verified_on' => $r['existing_verified_on'] ?? null,
        ],
        'proposed' => [
            'wikidata_english_label' => $r['wikidata_english_label'] !== null ? dsrc_clean($r['wikidata_english_label'], 200) : null,
            'tamil_name' => $propTa,
            'hindi_name' => $propHi,
            'lat' => $r['lat'] !== null ? (float)$r['lat'] : null,
            'lon' => $r['lon'] !== null ? (float)$r['lon'] : null,
            'wikidata_qid' => $r['wikidata_qid'] !== null ? dsrc_clean($r['wikidata_qid'], 32) : null,
            'osm_id' => $r['osm_id'] !== null ? dsrc_clean($r['osm_id'], 64) : null,
        ],
    ];
}

function get_staged_review_list(mysqli $conn, ?string $statusFilter = null): array {
    $sql = "SELECT s.*,
                   d.name AS existing_name, d.name_ta AS existing_name_ta, d.name_hi AS existing_name_hi,
                   d.latitude AS existing_lat, d.longitude AS existing_lon,
                   d.source_url AS existing_source_url, d.verified_on AS existing_verified_on
            FROM destination_source_checks_staging s
            LEFT JOIN destinations d ON s.destination_id = d.id";
    if ($statusFilter !== null && $statusFilter !== '' && $statusFilter !== 'all') {
        $sql .= " WHERE s.approval_status = ? ORDER BY s.coord_flagged DESC, s.destination_id ASC LIMIT 100";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('s', $statusFilter);
    } else {
        $sql .= " ORDER BY FIELD(s.approval_status, 'flagged_manual_review', 'pending_review', 'approved', 'rejected'), s.destination_id ASC LIMIT 100";
        $stmt = $conn->prepare($sql);
    }

    $items = [];
    if ($stmt && $stmt->execute()) {
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $items[] = format_staged_review_row($row);
        }
        $stmt->close();
    }

    $audit = [];
    $aStmt = $conn->prepare(
        "SELECT id, staging_id, destination_id, action, approved_by_user_id, approved_by_name,
                source_id, source_url, applied_fields, review_note, created_at
         FROM destination_approval_audit
         ORDER BY id DESC
         LIMIT 20"
    );
    if ($aStmt && $aStmt->execute()) {
        $res = $aStmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $audit[] = $row;
        }
        $aStmt->close();
    }

    return [
        'status' => 'success',
        'staged_records' => $items,
        'audit_trail' => $audit,
    ];
}

function get_staged_review_detail(mysqli $conn, int $stagingId): ?array {
    $stmt = $conn->prepare(
        "SELECT s.*,
                d.name AS existing_name, d.name_ta AS existing_name_ta, d.name_hi AS existing_name_hi,
                d.latitude AS existing_lat, d.longitude AS existing_lon,
                d.source_url AS existing_source_url, d.verified_on AS existing_verified_on
         FROM destination_source_checks_staging s
         LEFT JOIN destinations d ON s.destination_id = d.id
         WHERE s.id = ?
         LIMIT 1"
    );
    if (!$stmt) return null;
    $stmt->bind_param('i', $stagingId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? format_staged_review_row($row) : null;
}

/**
 * Execute an authenticated, admin-only review action (`approve`, `reject`, `apply_coordinates`).
 * Identity is derived ONLY from the signed HMAC bearer token (`$authToken`), ignoring any `user_id` in `$params`.
 */
function review_staged_record(mysqli $conn, array $params, ?string $authToken = null): array {
    $reviewer = authenticate_user_from_token($conn, $authToken);
    if ($reviewer === null) {
        return ['http_code' => 401, 'status' => 'error', 'message' => 'Authentication required: missing or invalid bearer token.'];
    }
    if ((int)($reviewer['is_admin'] ?? 0) !== 1) {
        return ['http_code' => 403, 'status' => 'error', 'message' => 'Forbidden: admin reviewer privileges required.'];
    }

    $action = strtolower(trim((string)($params['action'] ?? '')));
    $stagingId = (int)($params['staging_id'] ?? 0);
    $confirmFlagged = (bool)($params['confirm_flagged'] ?? false);
    $confirmCoords = (bool)($params['confirm_coordinates'] ?? false);
    $nameTaChoice = strtolower(trim((string)($params['name_ta_choice'] ?? 'keep'))); // default keep existing
    $nameHiChoice = strtolower(trim((string)($params['name_hi_choice'] ?? 'keep'))); // default keep existing
    $note = dsrc_clean((string)($params['note'] ?? ''), 255);

    if (!in_array($action, ['approve', 'reject', 'apply_coordinates'], true) || $stagingId <= 0) {
        return ['http_code' => 400, 'status' => 'error', 'message' => 'Valid action (approve|reject|apply_coordinates) and staging_id are required.'];
    }

    $stmt = $conn->prepare("SELECT * FROM destination_source_checks_staging WHERE id = ? LIMIT 1");
    $stmt->bind_param('i', $stagingId);
    $stmt->execute();
    $staged = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$staged) {
        return ['http_code' => 404, 'status' => 'error', 'message' => 'Staged record not found.'];
    }

    $currentStatus = (string)$staged['approval_status'];
    $destId = (int)$staged['destination_id'];
    $dStmt = $conn->prepare("SELECT id, name, name_ta, name_hi, latitude, longitude, source_url, verified_on FROM destinations WHERE id = ? LIMIT 1");
    $dStmt->bind_param('i', $destId);
    $dStmt->execute();
    $dest = $dStmt->get_result()->fetch_assoc();
    $dStmt->close();

    if (!$dest) {
        return ['http_code' => 404, 'status' => 'error', 'message' => 'Target destination not found.'];
    }

    $now = date('Y-m-d H:i:s');
    $srcId = 'wikidata_destinations';
    $srcUrl = dsrc_clean((string)$staged['source_url'], 255);

    // Separate, explicit action for coordinates (requires extra confirmation & delta < 500 m)
    if ($action === 'apply_coordinates') {
        if (!$confirmCoords) {
            return ['http_code' => 400, 'status' => 'error', 'message' => 'Applying coordinates requires explicit confirm_coordinates=true.'];
        }
        $dist = $staged['distance_m'] !== null ? (int)$staged['distance_m'] : null;
        if ($dist === null || $dist >= 500 || (int)$staged['coord_flagged'] === 1) {
            return ['http_code' => 400, 'status' => 'error', 'message' => 'Coordinate application rejected: delta must be under 500 m and unflagged.'];
        }
        $valChk = WikidataDestinationAdapter::validateRecord($staged, date('Y-m-d'));
        if (empty($valChk['valid']) || $staged['lat'] === null || $staged['lon'] === null) {
            return ['http_code' => 422, 'status' => 'error', 'message' => 'Invalid coordinates cannot be applied.'];
        }

        $oldValues = ['latitude' => $dest['latitude'], 'longitude' => $dest['longitude']];
        $newValues = ['latitude' => (float)$staged['lat'], 'longitude' => (float)$staged['lon']];

        $conn->begin_transaction();
        try {
            $up = $conn->prepare("UPDATE destinations SET latitude = ?, longitude = ? WHERE id = ? LIMIT 1");
            $nLat = (float)$staged['lat'];
            $nLon = (float)$staged['lon'];
            $up->bind_param('ddi', $nLat, $nLon, $destId);
            $up->execute();
            $up->close();

            $oldJson = json_encode($oldValues, JSON_UNESCAPED_UNICODE);
            $newJson = json_encode($newValues, JSON_UNESCAPED_UNICODE);
            $applied = 'latitude,longitude';
            $act = 'apply_coordinates';
            $aStmt = $conn->prepare(
                "INSERT INTO destination_approval_audit
                 (staging_id, destination_id, action, approved_by_user_id, approved_by_name, source_id, source_url, old_values_json, new_values_json, applied_fields, review_note, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $aStmt->bind_param('iisissssssss', $stagingId, $destId, $act, $reviewer['id'], $reviewer['name'], $srcId, $srcUrl, $oldJson, $newJson, $applied, $note, $now);
            $aStmt->execute();
            $aStmt->close();
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            return ['http_code' => 500, 'status' => 'error', 'message' => 'Failed applying coordinates.'];
        }
        return ['http_code' => 200, 'status' => 'success', 'message' => 'Coordinates updated with audit.', 'applied_fields' => ['latitude', 'longitude']];
    }

    // Prevent double approval/rejection
    if (in_array($currentStatus, ['approved', 'rejected'], true)) {
        return ['http_code' => 409, 'status' => 'error', 'message' => "Record already {$currentStatus}; cannot be applied twice."];
    }

    if ($action === 'reject') {
        $conn->begin_transaction();
        try {
            $newStatus = 'rejected';
            $uStmt = $conn->prepare("UPDATE destination_source_checks_staging SET approval_status = ? WHERE id = ?");
            $uStmt->bind_param('si', $newStatus, $stagingId);
            $uStmt->execute();
            $uStmt->close();

            $oldJson = json_encode(['name_ta' => $dest['name_ta'], 'name_hi' => $dest['name_hi']], JSON_UNESCAPED_UNICODE);
            $newJson = json_encode(['status' => 'rejected'], JSON_UNESCAPED_UNICODE);
            $applied = 'none';
            $act = 'rejected';
            $aStmt = $conn->prepare(
                "INSERT INTO destination_approval_audit
                 (staging_id, destination_id, action, approved_by_user_id, approved_by_name, source_id, source_url, old_values_json, new_values_json, applied_fields, review_note, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $aStmt->bind_param('iisissssssss', $stagingId, $destId, $act, $reviewer['id'], $reviewer['name'], $srcId, $srcUrl, $oldJson, $newJson, $applied, $note, $now);
            $aStmt->execute();
            $aStmt->close();
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            return ['http_code' => 500, 'status' => 'error', 'message' => 'Failed recording rejection.'];
        }
        return ['http_code' => 200, 'status' => 'success', 'message' => 'Staged record rejected.', 'approval_status' => 'rejected'];
    }

    // Approval path: flagged confirmation + validation gate
    if (($currentStatus === 'flagged_manual_review' || (int)$staged['coord_flagged'] === 1) && !$confirmFlagged) {
        return ['http_code' => 400, 'status' => 'error', 'message' => 'Flagged record requires explicit manual review confirmation (confirm_flagged=true).'];
    }

    $valChk = WikidataDestinationAdapter::validateRecord($staged, date('Y-m-d'));
    if (empty($valChk['valid'])) {
        return ['http_code' => 422, 'status' => 'error', 'message' => 'Invalid staged record cannot be approved: ' . implode('; ', $valChk['errors'])];
    }

    // Coordinates are NEVER auto-applied during `approve`; only non-empty names + source_url/verified_on
    $oldValues = [];
    $newValues = [];
    $setClauses = [];
    $bindTypes = '';
    $bindParams = [];
    $appliedList = [];

    $processNameField = function (string $destCol, ?string $existingVal, ?string $proposedVal, string $choice) use (&$oldValues, &$newValues, &$setClauses, &$bindTypes, &$bindParams, &$appliedList) {
        $propClean = $proposedVal !== null ? trim($proposedVal) : '';
        $exClean = $existingVal !== null ? trim($existingVal) : '';
        if ($propClean === '') {
            return; // Never overwrite with empty/NULL
        }
        if ($exClean === '') {
            // Existing is empty -> safe to apply proposed unless explicitly kept empty? Applying non-empty fills missing label
            $oldValues[$destCol] = $existingVal;
            $newValues[$destCol] = $propClean;
            $setClauses[] = "`{$destCol}` = ?";
            $bindTypes .= 's';
            $bindParams[] = $propClean;
            $appliedList[] = $destCol;
            return;
        }
        if ($exClean !== $propClean) {
            $oldValues[$destCol] = $exClean;
            if ($choice === 'replace') {
                $newValues[$destCol] = $propClean;
                $setClauses[] = "`{$destCol}` = ?";
                $bindTypes .= 's';
                $bindParams[] = $propClean;
                $appliedList[] = $destCol;
            } else {
                // Default: keep existing
                $newValues[$destCol] = $exClean . ' (kept_existing)';
            }
        }
    };

    $processNameField('name_ta', $dest['name_ta'], $staged['tamil_name'], $nameTaChoice);
    $processNameField('name_hi', $dest['name_hi'], $staged['hindi_name'], $nameHiChoice);

    if (!empty($staged['source_url'])) {
        $oldValues['source_url'] = $dest['source_url'];
        $newValues['source_url'] = $staged['source_url'];
        $setClauses[] = "`source_url` = ?";
        $bindTypes .= 's';
        $bindParams[] = (string)$staged['source_url'];
        $appliedList[] = 'source_url';
    }
    if (!empty($staged['verified_on'])) {
        $oldValues['verified_on'] = $dest['verified_on'];
        $newValues['verified_on'] = $staged['verified_on'];
        $setClauses[] = "`verified_on` = ?";
        $bindTypes .= 's';
        $bindParams[] = (string)$staged['verified_on'];
        $appliedList[] = 'verified_on';
    }

    $conn->begin_transaction();
    try {
        if (!empty($setClauses)) {
            $sql = "UPDATE destinations SET " . implode(', ', $setClauses) . " WHERE id = ? LIMIT 1";
            $bindTypes .= 'i';
            $bindParams[] = $destId;
            $up = $conn->prepare($sql);
            $up->bind_param($bindTypes, ...$bindParams);
            $up->execute();
            $up->close();
        }

        $approvedStatus = 'approved';
        $uStg = $conn->prepare("UPDATE destination_source_checks_staging SET approval_status = ? WHERE id = ?");
        $uStg->bind_param('si', $approvedStatus, $stagingId);
        $uStg->execute();
        $uStg->close();

        // Sync approved row into destination_source_checks (used for visibility gating)
        $uLive = $conn->prepare(
            "INSERT INTO destination_source_checks
             (destination_id, destination_name, wikidata_english_label, tamil_name, hindi_name, lat, lon, stored_lat, stored_lon, distance_m, category, osm_id, wikidata_qid, coord_flagged, diff_summary, validation_result, source_url, licence, attribution, fetched_at, verified_on, approval_status, match_confidence, content_hash)
             SELECT destination_id, destination_name, wikidata_english_label, tamil_name, hindi_name, lat, lon, stored_lat, stored_lon, distance_m, category, osm_id, wikidata_qid, coord_flagged, diff_summary, validation_result, source_url, licence, attribution, fetched_at, verified_on, approval_status, match_confidence, content_hash
             FROM destination_source_checks_staging WHERE id = ?
             ON DUPLICATE KEY UPDATE
               approval_status = 'approved',
               tamil_name = VALUES(tamil_name),
               hindi_name = VALUES(hindi_name),
               verified_on = VALUES(verified_on)"
        );
        if ($uLive) {
            $uLive->bind_param('i', $stagingId);
            $uLive->execute();
            $uLive->close();
        }

        $oldJson = json_encode($oldValues, JSON_UNESCAPED_UNICODE);
        $newJson = json_encode($newValues, JSON_UNESCAPED_UNICODE);
        $appliedStr = !empty($appliedList) ? implode(',', $appliedList) : 'none';
        $act = 'approved';

        $aStmt = $conn->prepare(
            "INSERT INTO destination_approval_audit
             (staging_id, destination_id, action, approved_by_user_id, approved_by_name, source_id, source_url, old_values_json, new_values_json, applied_fields, review_note, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $aStmt->bind_param('iisissssssss', $stagingId, $destId, $act, $reviewer['id'], $reviewer['name'], $srcId, $srcUrl, $oldJson, $newJson, $appliedStr, $note, $now);
        $aStmt->execute();
        $aStmt->close();

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        tc_log_server_error('destination-sources', 'Apply update failed: ' . $e->getMessage());
        return [
            'http_code' => 500,
            'status' => 'error',
            'error_code' => 'APPLY_UPDATE_FAILED',
            'message' => 'Failed applying approved update.'
        ];
    }

    return [
        'http_code' => 200,
        'status' => 'success',
        'message' => 'Staged record approved (coordinates untouched).',
        'approval_status' => 'approved',
        'applied_fields' => $appliedList,
    ];
}

if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');

    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $rawBody = file_get_contents('php://input');
        $body = json_decode((string)$rawBody, true);
        if (!is_array($body)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid JSON request body']);
            exit;
        }
        $res = review_staged_record($conn, $body, null);
        $code = (int)($res['http_code'] ?? 200);
        unset($res['http_code']);
        http_response_code($code);
        echo json_encode($res, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['status' => 'error', 'message' => 'Only GET and POST requests are allowed']);
        exit;
    }

    if (isset($_GET['staging_id'])) {
        $reviewer = authenticate_user_from_token($conn, null);
        if ($reviewer === null) {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'message' => 'Authentication required']);
            exit;
        }
        if ((int)$reviewer['is_admin'] !== 1) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Admin privileges required']);
            exit;
        }
        $detail = get_staged_review_detail($conn, (int)$_GET['staging_id']);
        if (!$detail) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Staged record not found']);
            exit;
        }
        echo json_encode(['status' => 'success', 'record' => $detail], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (($_GET['mode'] ?? '') === 'review') {
        $reviewer = authenticate_user_from_token($conn, null);
        if ($reviewer === null) {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'message' => 'Authentication required']);
            exit;
        }
        if ((int)$reviewer['is_admin'] !== 1) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Admin privileges required']);
            exit;
        }
        $statusFilter = isset($_GET['status']) ? (string)$_GET['status'] : null;
        echo json_encode(
            get_staged_review_list($conn, $statusFilter),
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
        );
        exit;
    }

    $destId = isset($_GET['destination_id']) ? (int)$_GET['destination_id'] : null;
    $q = isset($_GET['q']) ? (string)$_GET['q'] : null;

    echo json_encode(
        get_destination_sources_payload($conn, $destId, $q),
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    );
}
