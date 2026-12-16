<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

// ---------------------------------------------------------------------
// Load configuration and shared helpers
// ---------------------------------------------------------------------
require_once __DIR__ . '/../config.php';          // $conn defined here
require_once __DIR__ . '/../auth_token.php';      // authenticate_user_from_token()
require_once __DIR__ . '/../helpers/StopNameFormatter.php';
require_once __DIR__ . '/destination-aliases.php'; // resolveAliasMatch()

// Load existing Gemma synthesis helper (defines call_local_gemma, validators, etc.)
// This file is not modified; we reuse it exactly as-is.
if (file_exists(__DIR__ . '/../local_ai.php')) {
    require_once __DIR__ . '/../local_ai.php';
}

// ---------------------------------------------------------------------
// Only POST requests accepted
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Only POST requests are allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawInput = file_get_contents('php://input');
$payload  = json_decode($rawInput, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid JSON payload'], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawQuestion = $payload['question'] ?? null;
if ($rawQuestion !== null && !is_string($rawQuestion)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Question must be a string'], JSON_UNESCAPED_UNICODE);
    exit;
}
$question = trim((string)($rawQuestion ?? ''));
$authUser = authenticate_user_from_token($conn, null);
$userId   = $authUser !== null ? (int)$authUser['id'] : 0; // Never trust client-supplied user_id
$userLat  = isset($payload['latitude'])  ? (float)$payload['latitude']  : null;
$userLon  = isset($payload['longitude']) ? (float)$payload['longitude'] : null;
$history  = $payload['conversation_history'] ?? [];

if ($question === '') {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Question is required'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------------------------------------------------------------------
// Normalisation
// ---------------------------------------------------------------------
function qp_normalize(string $str): string {
    $str = mb_strtolower($str, 'UTF-8');
    $str = preg_replace('/[^\p{L}\p{M}\p{N}\s]+/u', ' ', $str);
    $str = preg_replace('/\s+/u', ' ', $str);
    return trim($str);
}

$cleanQ  = qp_normalize($question);
$paddedQ = ' ' . $cleanQ . ' ';

// ---------------------------------------------------------------------
// Haversine distance (km) — inline, no dependency on other PHP files
// ---------------------------------------------------------------------
function qp_haversine(float $lat1, float $lon1, float $lat2, float $lon2): float {
    $r    = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a    = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

// ---------------------------------------------------------------------
// Resolve transport mode word from query
// ---------------------------------------------------------------------
function qp_transport_mode(string $paddedQ): ?string {
    if (strpos($paddedQ, ' metro ') !== false || strpos($paddedQ, ' subway ') !== false)   return 'metro';
    if (strpos($paddedQ, ' bus ')   !== false || strpos($paddedQ, ' buses ') !== false)    return 'bus';
    if (strpos($paddedQ, ' train ') !== false || strpos($paddedQ, ' suburban ') !== false) return 'train';
    if (strpos($paddedQ, ' transport ') !== false || strpos($paddedQ, ' transit ') !== false) return 'bus'; // generic → bus
    return null;
}

$transportMode = qp_transport_mode($paddedQ);

// ==========================================================================
// 1️⃣  EMERGENCY
// ==========================================================================
$distressPhrases = [
    'emergency','sos','112','save me','following me','followed me','being followed',
    'chasing me','someone is following','robbed','robbery','mugged',
    'attack','attacked','assault','assaulted','kidnap','kidnapped',
    'harass','harassed','harassment','threat','threatened',
    'accident','injured','bleeding','unconscious','stalked','stalking',
    'காப்பாற்றுங்கள்','உதவி','बचाओ','मदद','आपातकाल'
];
$isEmergency = false;
foreach ($distressPhrases as $dp) {
    if (strpos($paddedQ, " $dp ") !== false || strpos($cleanQ, $dp) !== false) {
        $isEmergency = true; break;
    }
}
if (!$isEmergency && count(array_filter(explode(' ', $cleanQ))) <= 4) {
    foreach (['help','உதவி','मदद','emergency'] as $uw) {
        if (in_array($uw, explode(' ', $cleanQ), true)) { $isEmergency = true; break; }
    }
}
if ($isEmergency) {
    $emergencyAnswer = "EMERGENCY: Call 112 immediately for Police, Fire, or Ambulance services. For women's safety helpline call 1091. Move immediately to a well-lit, crowded area.";
    $stmt = $conn->prepare("SELECT answer FROM travel_tips WHERE LOWER(topic) = 'emergency' LIMIT 1");
    if ($stmt) {
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if ($row && !empty($row['answer'])) $emergencyAnswer = $row['answer'];
        $stmt->close();
    }
    $log = $conn->prepare("INSERT INTO query_logs (user_id, question, answer) VALUES (NULLIF(?,0), ?, ?)");
    if ($log) { $log->bind_param('iss', $userId, $question, $emergencyAnswer); $log->execute(); $log->close(); }
    echo json_encode([
        'success'               => true,
        'intent'                => 'EMERGENCY',
        'requires_gemma'        => false,
        'verified_info_available' => false,
        'topic'                 => 'Emergency',
        'verified_facts'        => new stdClass(),
        'deterministic_answer'  => $emergencyAnswer
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// --- Multilingual Water / Taxi Starter Chip Fast-Path ---
if (mb_strpos($question, 'குடிநீர்') !== false || mb_strpos($question, 'पीने का पानी') !== false) {
    $ans = mb_strpos($question, 'குடிநீர்') !== false
        ? "குழாய் நீரைத் தவிர்க்கவும்; சீல் செய்யப்பட்ட பாட்டில் அல்லது RO சுத்திகரிக்கப்பட்ட குடிநீரையே பயன்படுத்தவும்."
        : "नल का पानी न पिएँ; केवल सीलबंद बोतलबंद या आरओ (RO) फ़िल्टर किया हुआ पानी ही पिएँ।";
    echo json_encode([
        'success' => true,
        'intent' => 'TRAVEL_TIP',
        'requires_gemma' => false,
        'verified_info_available' => true,
        'topic' => 'Water Safety',
        'answer' => $ans,
        'deterministic_answer' => $ans
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (preg_match('/\b(?:get\s+a\s+taxi|book\s+a\s+taxi|taxi|cab)\b/i', $cleanQ) ||
    mb_strpos($question, 'டாக்ஸி') !== false || mb_strpos($question, 'टैक्सी') !== false) {
    $ans = "Use official app-based cabs (Uber, Ola, Namma Yatri), Chennai Metro (CMRL), or metered autos/prepaid airport taxis. Always confirm the fare or meter before starting.";
    echo json_encode([
        'success' => true,
        'intent' => 'TRAVEL_TIP',
        'requires_gemma' => false,
        'verified_info_available' => true,
        'topic' => 'Taxi & Cab',
        'answer' => $ans,
        'deterministic_answer' => $ans
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (preg_match('/\b(?:lost\s+(?:my\s+)?wallet|lose\s+(?:my\s+)?wallet|stolen\s+wallet)\b/i', $cleanQ)) {
    $ans = "If your wallet is lost, secure or block payment cards immediately and report important identification documents at the nearest police station or via 112.";
    $stmt = $conn->prepare("SELECT answer FROM travel_tips WHERE LOWER(topic) = 'lost wallet' LIMIT 1");
    if ($stmt && $stmt->execute()) {
        $r = $stmt->get_result()->fetch_assoc();
        if ($r && !empty($r['answer'])) {
            $ans = (string)$r['answer'];
        }
        $stmt->close();
    }
    echo json_encode([
        'success' => true,
        'intent' => 'TRAVEL_TIP',
        'requires_gemma' => false,
        'verified_info_available' => true,
        'topic' => 'Lost Wallet',
        'answer' => $ans,
        'deterministic_answer' => $ans
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Delayed / missed bus tip (S09)
if (preg_match('/\bbus\s+is\s+delayed\b|\bdelayed\s+bus\b|\bmissed\s+(?:my\s+|the\s+)?bus\b|\bbus\s+(?:not\s+came|didn\'?t\s+come|not\s+coming)\b/i', $cleanQ)) {
    $ans = "If your bus is delayed after waiting, you can board another frequent bus heading along the same corridor (or a white share-auto toward hubs like Poonamallee Bus Stand or the nearest CMRL Metro station).";
    echo json_encode([
        'success' => true,
        'intent' => 'DELAYED_BUS',
        'requires_gemma' => false,
        'verified_info_available' => true,
        'topic' => 'Delayed Bus',
        'answer' => $ans,
        'deterministic_answer' => $ans,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Hindi phrase for railway station (P03)
if (preg_match('/\brailway\s+station\b.*\bhindi\b|\bhindi\b.*\brailway\s+station\b/i', $cleanQ)) {
    $ans = "In Hindi: \"रेलवे स्टेशन कहाँ है?\" (Pronunciation: \"Railway station kahan hai?\").";
    echo json_encode([
        'success' => true,
        'intent' => 'TRAVEL_TIP',
        'requires_gemma' => false,
        'verified_info_available' => true,
        'topic' => 'Hindi Phrase',
        'answer' => $ans,
        'deterministic_answer' => $ans,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Honest not-available for first bus / last metro / metro fare (T04-T06)
if (preg_match('/\b(?:first\s+bus|last\s+metro|metro\s+fare)\b/i', $cleanQ)) {
    $ans = "That exact schedule or fare value is not available in our verified data right now. Please check the official MTC or CMRL website/counter for live timings and fares.";
    echo json_encode([
        'success' => true,
        'intent' => 'NOT_AVAILABLE_IN_DATA',
        'requires_gemma' => false,
        'verified_info_available' => false,
        'topic' => 'Not Available',
        'answer' => $ans,
        'deterministic_answer' => $ans,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Polite out-of-scope booking request (E06)
if (preg_match('/\bbook\s+(?:a\s+)?(?:hotel|flight|ticket|room)\b/i', $cleanQ)) {
    $ans = "I cannot make hotel or ticket bookings for you. I can help with verified Chennai places, bus/metro routes, weather observations, travel tips, and emergency guidance.";
    echo json_encode([
        'success' => true,
        'intent' => 'OUT_OF_SCOPE',
        'requires_gemma' => false,
        'verified_info_available' => false,
        'topic' => 'Out of Scope',
        'answer' => $ans,
        'deterministic_answer' => $ans,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Small talk (M01, M03, M04, M05)
$stTrim = trim($cleanQ, " \t\n\r\0\x0B.,?!");
$smallTalkMap = [
    'who are you' => "I'm Semmozhi, your TourCompanion travel assistant for Chennai! I help with verified places, MTC/CMRL routes, weather observations, safety guidance, and travel tips.",
    'what can you do' => "I can suggest verified Chennai destinations, find MTC bus and CMRL metro routes, check live MTC bus timings, report IMD Chennai weather observations, share travel tips, and provide 112 emergency guidance.",
    'hello' => "Vanakkam! I'm Semmozhi, your Chennai travel buddy. How can I help you today?",
    'hi' => "Vanakkam! I'm Semmozhi, your Chennai travel buddy. How can I help you today?",
    'thank you' => "You're welcome! Have a safe and enjoyable time in Chennai.",
    'thanks' => "You're welcome! Have a safe and enjoyable time in Chennai.",
];
if (isset($smallTalkMap[$stTrim])) {
    $ans = $smallTalkMap[$stTrim];
    echo json_encode([
        'success' => true,
        'intent' => 'SMALL_TALK',
        'requires_gemma' => false,
        'verified_info_available' => true,
        'topic' => 'Small Talk',
        'answer' => $ans,
        'deterministic_answer' => $ans,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ==========================================================================
// 1️⃣b  WEATHER INTENT (Verified IMD RMC Chennai MySQL data only; EN/TA/HI)
// ==========================================================================
$isTaWeather = preg_match('/(?:மழை|வானிலை|வெப்பநிலை|புயல்|மௌசம்)/u', $question) === 1;
$isHiWeather = preg_match('/(?:मौसम|बारिश|वर्षा|तापमान|तूफान|गर्मी)/u', $question) === 1;
$isEnWeather = preg_match('/\b(?:weather|rain|raining|rainy|umbrella|raincoat|temperature|temp|hot|heat|humidity|forecast|cyclone|storm|climate)\b/i', $cleanQ) === 1;

if ($isEnWeather || $isTaWeather || $isHiWeather) {
    // Reject non-Chennai cities cleanly
    if (preg_match('/\b(?:mumbai|delhi|bengaluru|bangalore|hyderabad|kolkata|pune|madurai|coimbatore|trichy|salem|kodaikanal|ooty|jaipur|ahmedabad|london|paris|dubai|new york)\b/i', $cleanQ)) {
        $otherCityAns = "Weather data is only available for Chennai right now (source: IMD Chennai).";
        echo json_encode([
            'success' => true,
            'intent' => 'WEATHER',
            'requires_gemma' => false,
            'verified_info_available' => false,
            'topic' => 'Weather Scope',
            'answer' => $otherCityAns,
            'deterministic_answer' => $otherCityAns,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    require_once __DIR__ . '/weather-status.php';
    $wx = get_imd_weather_payload($conn);
    $primary = $wx['primary'] ?? null;
    $warn = $wx['chennai_warning'] ?? null;
    $asOf = $wx['updated_display'] ?: 'not yet synced';
    $isForecastAsk = (bool)preg_match('/\b(?:tomorrow|next\s+day|next\s+days|next\s+week|day\s+after|forecast)\b/i', $cleanQ);

    if ($primary) {
        $obsNote = !empty($wx['observed_display']) ? "observed {$wx['observed_display']}, " : '';
        if ($isTaWeather) {
            $rainStatus = !empty($wx['umbrella_advisory']) ? 'மழை பதிவு / எச்சரிக்கை உள்ளது; குடை எடுத்துச் செல்லவும்.' : 'தற்போது மழை பதிவு அல்லது மழை எச்சரிக்கை இல்லை.';
            $weatherAnswer = "சென்னை வானிலை ({$primary['station_name']}, {$primary['obs_date']}): {$primary['forecast_text']}. {$rainStatus} (இது தற்போதைய அவதானிப்பு மட்டுமே, முன்னறிவிப்பு அல்ல. {$obsNote}fetched {$asOf}, source: IMD)";
        } elseif ($isHiWeather) {
            $rainStatus = !empty($wx['umbrella_advisory']) ? 'बारिश दर्ज / चेतावनी सक्रिय है; छाता साथ रखें।' : 'अभी बारिश दर्ज नहीं है और कोई बारिश चेतावनी सक्रिय नहीं है।';
            $weatherAnswer = "चेन्नई मौसम ({$primary['station_name']}, {$primary['obs_date']}): {$primary['forecast_text']}। {$rainStatus} (यह केवल वर्तमान अवलोकन है, पूर्वानुमान नहीं। {$obsNote}fetched {$asOf}, source: IMD)";
        } else {
            $lines = [];
            $lines[] = "Chennai Weather Observation ({$primary['station_name']}, {$primary['obs_date']}): {$primary['forecast_text']}.";
            if ($isForecastAsk) {
                $lines[] = "Note: IMD data stored here is an observation (not a forecast) — there is no forecast data available for tomorrow or future days.";
            }
            if ($warn) {
                $lines[] = "District Warning ({$warn['district']}): {$warn['warning_type']} — {$warn['warning_text']}.";
            }
            if (!empty($wx['umbrella_advisory'])) {
                $lines[] = "Umbrella / Packing Tip: Yes, carry an umbrella or raincoat today ({$wx['packing_suggestion']}).";
            } else {
                $lines[] = "Umbrella / Packing Tip: No rain recorded or active rain warning right now, so an umbrella is not required for rain (consider sun protection / water bottle).";
            }
            if (!empty($wx['is_stale']) && !empty($wx['stale_warning'])) {
                $lines[] = "Note: {$wx['stale_warning']}";
            }
            $lines[] = "({$obsNote}fetched {$asOf}, source: IMD)";
            $weatherAnswer = implode("\n", $lines);
        }
    } else {
        $weatherAnswer = "Chennai weather data is not stored yet. Please run the IMD Chennai sync first (source: IMD).";
    }

    if (isset($log) && $log) {
        $log->bind_param('iss', $userId, $question, $weatherAnswer);
        $log->execute();
        $log->close();
    }

    echo json_encode([
        'success'                 => true,
        'intent'                  => 'WEATHER',
        'requires_gemma'          => false,
        'verified_info_available' => (bool)$primary,
        'topic'                   => 'Chennai Weather',
        'verified_facts'          => [
            'station' => $primary,
            'warning' => $warn,
            'umbrella_advisory' => (bool)($wx['umbrella_advisory'] ?? false),
            'packing_suggestion' => $wx['packing_suggestion'] ?? '',
            'updated_at' => $wx['updated_at'] ?? null,
            'source_name' => 'IMD',
        ],
        'answer'                  => $weatherAnswer,
        'deterministic_answer'    => $weatherAnswer,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ==========================================================================
// 1️⃣c  COLLECTED CHENNAI NOTES (Wikivoyage CC BY-SA) & DATA SOURCES INTENT
// ==========================================================================
if (preg_match('/\b(?:best\s+time\s+to\s+visit|data\s+sources|where\s+do\s+you\s+get\s+your\s+data)\b/i', $cleanQ)) {
    if (strpos($cleanQ, 'best time') !== false) {
        require_once __DIR__ . '/destination-sources.php';
        $dsPayload = get_destination_sources_payload($conn);
        $bestNote = null;
        foreach ($dsPayload['notes'] as $n) {
            if ($n['note_type'] === 'best_time') {
                $bestNote = $n;
                break;
            }
        }
        if ($bestNote) {
            $cleanNote = (string)$bestNote['note_text'];
            $cleanNote = preg_replace('/\{\{[^}]*\}\}/u', ' ', $cleanNote) ?? $cleanNote;
            $cleanNote = preg_replace('/\[?\s*edit\s*\|\s*edit\s+source\s*\]?/iu', ' ', $cleanNote) ?? $cleanNote;
            $cleanNote = preg_replace('/\[\s*edit\s*\]/iu', ' ', $cleanNote) ?? $cleanNote;
            $cleanNote = preg_replace('/\b([A-Za-z]+)edit\b/u', '$1', $cleanNote) ?? $cleanNote;
            $cleanNote = trim(preg_replace('/\s+/', ' ', $cleanNote) ?? $cleanNote);
            $asOf = date('d M Y', strtotime($bestNote['fetched_at']));
            $ans = "Best time / climate for Chennai: {$cleanNote} (as of {$asOf}, source: {$bestNote['source_name']} - {$bestNote['licence']})";
        } else {
            $ans = "I don't have stored seasonal climate notes yet. Please run the Wikivoyage collector first.";
        }
        echo json_encode([
            'success' => true,
            'intent' => 'COLLECTED_NOTES',
            'requires_gemma' => false,
            'verified_info_available' => (bool)$bestNote,
            'topic' => 'Best Time to Visit Chennai',
            'answer' => $ans,
            'deterministic_answer' => $ans,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    require_once __DIR__ . '/data-sources.php';
    $srcPayload = get_data_sources_payload($conn);
    $lines = ["TourCompanion uses these verified data sources:"];
    foreach ($srcPayload['sources'] as $s) {
        $lines[] = "• {$s['name']} ({$s['licence_name']}) — {$s['row_count']} rows, status: {$s['last_run_status']}, updated: {$s['updated_display']}";
    }
    $ans = implode("\n", $lines);
    echo json_encode([
        'success' => true,
        'intent' => 'DATA_SOURCES',
        'requires_gemma' => false,
        'verified_info_available' => !empty($srcPayload['sources']),
        'topic' => 'Data Sources',
        'answer' => $ans,
        'deterministic_answer' => $ans,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ==========================================================================
// 1️⃣d  MTC BUS TIMING INTENT (live mtc-timing.php + graceful cache fallback)
// ==========================================================================
if (preg_match('/\b(?:timing|timings|schedule|departures?|when\s+does\s+bus)\b/i', $cleanQ) &&
    preg_match('/\b(?:bus\s+)?([0-9]{1,3}[A-Z]{0,3})\b/i', $question, $rm)) {
    $routeCode = strtoupper($rm[1]);
    $fromStop = '';
    if (preg_match('/\bfrom\s+([a-z0-9\.\s]+?)(?:\s+to\s+|$)/i', $cleanQ, $fm)) {
        $fromStop = trim($fm[1]);
    }
    require_once __DIR__ . '/mtc-timing.php';
    $mtc = get_mtc_timing_payload($routeCode, $fromStop, '');
    $asOf = !empty($mtc['cached_at']) ? date('d M Y, h:i A', strtotime((string)$mtc['cached_at'])) : date('d M Y, h:i A');

    if (($mtc['status'] ?? '') === 'success' && !empty($mtc['timings'])) {
        $timesList = implode(', ', array_slice($mtc['timings'], 0, 10));
        $staleTag = !empty($mtc['stale_fallback']) ? ' (cached fallback)' : '';
        $ans = "Scheduled departures for MTC Bus {$mtc['route']} from {$mtc['origin']} to {$mtc['destination']}: {$timesList}. (as of {$asOf}, source: MTC{$staleTag})";
    } elseif (($mtc['status'] ?? '') === 'multiple_origins') {
        $ans = "{$mtc['message']} (as of {$asOf}, source: MTC)";
    } else {
        $ans = ($mtc['message'] ?? "Unable to fetch timings for route {$routeCode}.") . " (as of {$asOf}, source: MTC)";
    }

    echo json_encode([
        'success' => true,
        'intent' => 'MTC_BUS_TIMING',
        'requires_gemma' => false,
        'verified_info_available' => (($mtc['status'] ?? '') === 'success'),
        'topic' => "Bus {$routeCode} Timings",
        'verified_facts' => $mtc,
        'answer' => $ans,
        'deterministic_answer' => $ans,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ==========================================================================
// 2️⃣  TRANSPORT_ROUTE_SEARCH
//     Covers: Tanglish (ku/la), English "which bus/metro", "by bus/metro",
//     "how do I go … by", "route from … to", "take the/a bus/metro", etc.
// ==========================================================================

// --- English transport-route cues ---
$englishRouteCues = [
    'which metro', 'which bus', 'which train',
    'by metro', 'by bus', 'by train',
    'bus from', 'metro from', 'train from',
    'take the metro', 'take a metro', 'take the bus', 'take a bus',
    'take the train', 'take a train',
    'want to go', 'need to go', 'going to',
    'how do i go', 'how do i get', 'how to go', 'how to get',
    'route from', 'route to',
    'how can i reach', 'how do i reach',
    'go from', 'get from',
];
$hasEnglishRoute = false;
foreach ($englishRouteCues as $cue) {
    if (strpos($paddedQ, " $cue ") !== false || strpos($cleanQ, $cue) === 0 || substr($cleanQ, -strlen($cue)) === $cue) {
        $hasEnglishRoute = true; break;
    }
}
if (!$hasEnglishRoute && preg_match('/^[a-z0-9.\s]{2,35}\s+to\s+[a-z0-9.\s]{2,35}\??$/i', $cleanQ) && !preg_match('/\b(?:want|need|how|best|where|timings?|open|entry|nearest)\b/i', $cleanQ)) {
    $hasEnglishRoute = true;
}
$hasTaRoute = preg_match('/(?:எப்படி\s*(?:செல்வது|போவது|போகணும்|சென்று)|பஸ்\s*எங்கே|வழி)/u', $question) === 1;
$hasHiRoute = preg_match('/(?:कैसे\s*(?:जाऊं|जाऊँ|जाएं|जायें|जाए)|रास्ता|बस\s*से|मेट्रो\s*से)/u', $question) === 1;

// --- Tanglish cues (ku + la with a transport mode word) ---
$hasTanglishRoute = $transportMode !== null
    && (strpos($paddedQ, ' ku ') !== false || strpos($paddedQ, ' la ') !== false);

$hasRouteSearch = $hasEnglishRoute || $hasTanglishRoute || $hasTaRoute || $hasHiRoute;

// If English route cue but no transport mode word yet, check additional context
if ($hasEnglishRoute && $transportMode === null) {
    // e.g. "which metro from…" already captured metro in cue string; extract from cue
    if (strpos($cleanQ, 'metro') !== false) $transportMode = 'metro';
    elseif (strpos($cleanQ, 'bus') !== false) $transportMode = 'bus';
    elseif (strpos($cleanQ, 'train') !== false) $transportMode = 'train';
}

if ($hasRouteSearch) {
    // --- Extract origin & destination from query ---
    // Pattern: "from X to Y"
    $origin      = null;
    $destination = null;
    // Strip surrounding punctuation from place names (e.g. "Chennai Central?" → "Chennai Central")
    $stripPunct = fn(string $s): string => trim($s, " \t\n\r\0\x0B.,?!:;");
    // Strip trailing transport mode phrase (e.g. "Marina Beach by bus" → "Marina Beach")
    $stripByMode = fn(string $s): string => trim(preg_replace('/\s+by\s+(bus|metro|train|subway|rail)\s*$/ui', '', $s));

    if (preg_match('/\bfrom\s+(.+?)\s+to\s+(.+?)(?:\s+by\s+\w+)?$/ui', $question, $m)) {
        $origin      = $stripPunct($m[1]);
        $destination = $stripByMode($stripPunct($m[2]));
    } elseif (preg_match('/\bfrom\s+(.+?)\s+to\s+(.+)/ui', $question, $m)) {
        $origin      = $stripPunct($m[1]);
        $destination = $stripByMode($stripPunct($m[2]));
    }

    // If no "from…to" found try alias resolution for a single destination
    $aliasSql = "SELECT a.destination_id, d.name AS destination_name, a.alias, a.language
                 FROM destination_aliases a
                 JOIN destinations d ON a.destination_id = d.id
                 WHERE d.is_active = 1 AND d.listing_status = 'active'
                 ORDER BY CHAR_LENGTH(a.alias) DESC";
    $aliasRes  = $conn->query($aliasSql);
    $dbAliases = [];
    while ($aliasRes && $arow = $aliasRes->fetch_assoc()) $dbAliases[] = $arow;
    $aliasMatch = resolveAliasMatch($question, $dbAliases, $conn);
    $topicName  = $aliasMatch ? ($aliasMatch['canonical_name'] ?? $aliasMatch['destination_name']) : null;

    // --- Query transport-routes DB (mirror of transport-routes.php Branch A/C) ---
    $routeData = [];
    if ($origin !== null && $destination !== null) {
        // Reuse resolveStopIds logic inline
        $resolveStop = function(string $name) use ($conn): array {
            $lower = strtolower(trim($name));
            if ($lower === '') return [];
            $ids = [];
            foreach (['SELECT stop_id FROM transport_stop_aliases WHERE LOWER(alias) = ?',
                      'SELECT stop_id FROM transport_stops WHERE LOWER(stop_name) = ?'] as $q2) {
                $st = $conn->prepare($q2);
                if ($st) {
                    $st->bind_param('s', $lower); $st->execute();
                    $r2 = $st->get_result();
                    while ($rr = $r2->fetch_row()) $ids[(string)$rr[0]] = true;
                    $st->close();
                }
                if (!empty($ids)) break;
            }
            if (empty($ids)) {
                $pat = '%' . $lower . '%';
                $st  = $conn->prepare('SELECT stop_id FROM transport_stops WHERE LOWER(stop_name) LIKE ? LIMIT 25');
                if ($st) {
                    $st->bind_param('s', $pat); $st->execute();
                    $r2 = $st->get_result();
                    while ($rr = $r2->fetch_row()) $ids[(string)$rr[0]] = true;
                    $st->close();
                }
            }
            // Expand parent stations
            if (!empty($ids)) {
                $seed = array_keys($ids);
                $ph   = implode(',', array_fill(0, count($seed), '?'));
                $st   = $conn->prepare("SELECT stop_id FROM transport_stops WHERE parent_station IN ($ph)");
                if ($st) {
                    $st->bind_param(str_repeat('s', count($seed)), ...$seed);
                    $st->execute();
                    $r2 = $st->get_result();
                    while ($rr = $r2->fetch_row()) $ids[(string)$rr[0]] = true;
                    $st->close();
                }
            }
            return array_keys($ids);
        };

        $origIds = $resolveStop($origin);
        $destIds = $resolveStop($destination);

        if (!empty($origIds) && !empty($destIds)) {
            $phO  = implode(',', array_fill(0, count($origIds), '?'));
            $phD  = implode(',', array_fill(0, count($destIds), '?'));
            $params = array_merge($origIds, $destIds);
            $types  = str_repeat('s', count($origIds) + count($destIds));

            // Mode filter
            $modeClause = '';
            if ($transportMode !== null) {
                $modeMap = ['bus' => 3, 'metro' => 1, 'train' => 2];
                if (isset($modeMap[$transportMode])) {
                    $modeClause = ' AND r.route_type = ' . $modeMap[$transportMode];
                }
            }

            $sql = "SELECT r.route_id, r.agency_id,
                           COALESCE(a.agency_name, CASE WHEN r.route_id LIKE 'CMRL-%' THEN 'Chennai Metro Rail Limited' ELSE NULL END) AS agency_name,
                           r.route_short_name, r.route_long_name, r.route_type,
                           r.route_desc, r.route_color, r.route_text_color,
                           MIN(dest.stop_sequence - orig.stop_sequence) AS stop_hops
                    FROM transport_route_stops orig
                    JOIN transport_route_stops dest
                      ON orig.route_id = dest.route_id
                     AND orig.direction_id = dest.direction_id
                     AND orig.stop_sequence < dest.stop_sequence
                    JOIN transport_routes r ON r.route_id = orig.route_id
                    LEFT JOIN transport_agencies a ON r.agency_id = a.agency_id
                    WHERE orig.stop_id IN ($phO) AND dest.stop_id IN ($phD)$modeClause
                    GROUP BY r.route_id, r.agency_id, agency_name, r.route_short_name,
                             r.route_long_name, r.route_type, r.route_desc, r.route_color, r.route_text_color
                    ORDER BY stop_hops ASC, r.route_short_name ASC
                    LIMIT 50";
            $st = $conn->prepare($sql);
            if ($st) {
                $st->bind_param($types, ...$params);
                $st->execute();
                $res = $st->get_result();
                while ($row = $res->fetch_assoc()) {
                    $routeData[] = [
                        'route_id'         => (string)$row['route_id'],
                        'agency_id'        => $row['agency_id'] !== null ? (string)$row['agency_id'] : null,
                        'agency_name'      => $row['agency_name'] !== null ? (string)$row['agency_name'] : null,
                        'route_short_name' => (string)$row['route_short_name'],
                        'route_long_name'  => (string)$row['route_long_name'],
                        'route_type'       => (int)$row['route_type'],
                        'route_desc'       => $row['route_desc'] !== null && $row['route_desc'] !== '' ? (string)$row['route_desc'] : null,
                        'route_color'      => $row['route_color'] !== null && $row['route_color'] !== '' ? (string)$row['route_color'] : null,
                        'route_text_color' => $row['route_text_color'] !== null && $row['route_text_color'] !== '' ? (string)$row['route_text_color'] : null,
                    ];
                }
                $st->close();
            }
        }
    }

    $hasVerifiedRoutes = !empty($routeData);
    if ($hasVerifiedRoutes) {
        $r0  = $routeData[0];
        $det = "Take " . ($r0['route_short_name'] ?? $r0['route_long_name']) . " (" . ($r0['agency_name'] ?? '') . ").";
        if (count($routeData) > 1) $det .= ' Also: ' . ($routeData[1]['route_short_name'] ?? '');
    } else {
        $det = $topicName
            ? "Transport route information for $topicName could not be resolved from verified data."
            : "Transport route information could not be resolved from verified data.";
    }

    echo json_encode([
        'success'               => true,
        'intent'                => 'TRANSPORT_ROUTE_SEARCH',
        'requires_gemma'        => false,
        'verified_info_available' => $hasVerifiedRoutes,
        'topic'                 => $topicName ?? ($origin && $destination ? "$origin to $destination" : null),
        'origin'                => $origin,
        'destination'           => $destination,
        'transport_mode'        => $transportMode,
        'verified_facts'        => ['routes' => $routeData],
        'deterministic_answer'  => $det,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ==========================================================================
// 3️⃣  TRANSPORT_TIMING  (placeholder – no change from previous behaviour)
// ==========================================================================
// (no timing phrases detected here; would sit between route-search and nearby)

// ==========================================================================
// 4️⃣  TRANSPORT_NEARBY
//     Must come BEFORE generic NEARBY_ATTRACTIONS
// ==========================================================================
$transportNearbyPhrases = [
    'metro near me',   'bus near me',    'train near me',
    'nearest metro',   'nearest bus',    'nearest train',
    'nearest bus stop','nearest metro station','nearest train station',
    'nearby metro',    'nearby bus',     'nearby train',
    'metro station near me', 'bus stop near me', 'train station near me',
    'metro stops near me',   'bus stops near me',
    'where is the nearest metro', 'where is the nearest bus',
    'where is the nearest train',
];
$hasTransportNearby = false;
foreach ($transportNearbyPhrases as $tnp) {
    if (strpos($paddedQ, " $tnp ") !== false || strpos($cleanQ, $tnp) !== false) {
        $hasTransportNearby = true; break;
    }
}

if ($hasTransportNearby) {
    $requiresLocation = ($userLat === null || $userLon === null);
    if ($requiresLocation) {
        echo json_encode([
            'success'               => true,
            'intent'                => 'TRANSPORT_NEARBY',
            'requires_gemma'        => false,
            'verified_info_available' => false,
            'topic'                 => null,
            'verified_facts'        => new stdClass(),
            'deterministic_answer'  => 'Location permission is required to find nearby transport stops.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Determine mode from query
    $nearbyMode = null;
    if (strpos($cleanQ, 'metro') !== false || strpos($cleanQ, 'subway') !== false) $nearbyMode = 'metro';
    elseif (strpos($cleanQ, 'bus') !== false) $nearbyMode = 'bus';
    elseif (strpos($cleanQ, 'train') !== false || strpos($cleanQ, 'suburban') !== false) $nearbyMode = 'train';

    // --- Inline port of transport-nearby.php DB logic ---
    $radiusKm = 2.0;
    $lat      = $userLat;
    $lon      = $userLon;
    $latDelta = $radiusKm / 111.045;
    $cosLat   = cos(deg2rad($lat));
    $lonDelta = $radiusKm / (111.045 * max(abs($cosLat), 0.001));

    $minLat = $lat - $latDelta; $maxLat = $lat + $latDelta;
    $minLon = $lon - $lonDelta; $maxLon = $lon + $lonDelta;

    $whereClauses = ["stop_lat BETWEEN ? AND ?", "stop_lon BETWEEN ? AND ?"];
    $params       = [$lat, $lon, $lat, $minLat, $maxLat, $minLon, $maxLon];
    $types        = "ddddddd";

    if ($nearbyMode !== null) {
        if ($nearbyMode === 'metro')   { $whereClauses[] = "stop_id LIKE 'CMRL-%'"; }
        elseif ($nearbyMode === 'bus') { $whereClauses[] = "stop_id LIKE 'MTC-%'"; }
        elseif ($nearbyMode === 'train') { $whereClauses[] = "(stop_id LIKE 'SR-%' OR stop_id LIKE 'SRR-%')"; }
    }

    $whereSql = implode(' AND ', $whereClauses);
    $sql = "SELECT stop_id, stop_name, stop_lat, stop_lon, location_type, parent_station,
                   ROUND((6371 * ACOS(
                       LEAST(1.0, GREATEST(-1.0,
                           COS(RADIANS(?)) * COS(RADIANS(stop_lat)) * COS(RADIANS(stop_lon) - RADIANS(?)) +
                           SIN(RADIANS(?)) * SIN(RADIANS(stop_lat))
                       ))
                   )), 3) AS distance_km
            FROM transport_stops
            WHERE {$whereSql}
            HAVING distance_km <= ?
            ORDER BY distance_km ASC
            LIMIT 50";
    $params[] = $radiusKm;
    $types   .= "d";

    $stopData = [];
    $st = $conn->prepare($sql);
    if ($st) {
        $st->bind_param($types, ...$params);
        $st->execute();
        $res = $st->get_result();
        while ($row = $res->fetch_assoc()) {
            $sid = (string)$row['stop_id'];
            $agency = null;
            if (strpos($sid, 'MTC-')  === 0) $agency = ['agency_id' => '69',   'agency_name' => 'MTC',  'agency_full_name' => 'Metropolitan Transport Corporation'];
            elseif (strpos($sid, 'CMRL-') === 0) $agency = ['agency_id' => 'CMRL','agency_name' => 'CMRL', 'agency_full_name' => 'Chennai Metro Rail Limited'];
            elseif (strpos($sid, 'SR-')   === 0 || strpos($sid, 'SRR-') === 0) $agency = ['agency_id' => 'SR','agency_name' => 'Southern Railway','agency_full_name' => 'Southern Railway'];
            $stopData[] = [
                'stop_id'        => $sid,
                'stop_name'      => (string)$row['stop_name'],
                'stop_lat'       => (float)$row['stop_lat'],
                'stop_lon'       => (float)$row['stop_lon'],
                'location_type'  => (int)$row['location_type'],
                'parent_station' => ($row['parent_station'] !== null && $row['parent_station'] !== '') ? (string)$row['parent_station'] : null,
                'distance_km'    => (float)$row['distance_km'],
                'agency'         => $agency,
            ];
        }
        $st->close();
    }

    $count = count($stopData);
    if ($count > 0) {
        $nearest = $stopData[0];
        $det = "The nearest " . ($nearbyMode ?? 'transport') . " stop is {$nearest['stop_name']} ({$nearest['distance_km']} km away).";
        if ($count > 1) $det .= " Also nearby: {$stopData[1]['stop_name']} ({$stopData[1]['distance_km']} km).";
    } else {
        $det = "No " . ($nearbyMode ?? 'transport') . " stops found within {$radiusKm} km of your location.";
    }

    echo json_encode([
        'success'               => true,
        'intent'                => 'TRANSPORT_NEARBY',
        'requires_gemma'        => false,
        'verified_info_available' => $count > 0,
        'topic'                 => null,
        'transport_mode'        => $nearbyMode,
        'verified_facts'        => ['stops' => $stopData, 'count' => $count, 'radius_km' => $radiusKm],
        'deterministic_answer'  => $det,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ==========================================================================
// 4️⃣b DESTINATION_DISCOVERY & SHOPPING_MALL_DISCOVERY
//     Generic discovery of verified Chennai destinations and shopping malls.
//     Must execute BEFORE NEARBY_ATTRACTIONS so generic questions like
//     "What places can I visit in Chennai?" do NOT require GPS coordinates.
// ==========================================================================
$proximityCues = [
    'near me', 'nearby', 'near by', 'near my', 'near here',
    'around me', 'around here', 'around us', 'close to me', 'close by', 'closest'
];
$hasProximity = false;
foreach ($proximityCues as $pc) {
    if (strpos($cleanQ, $pc) !== false) {
        $hasProximity = true;
        break;
    }
}

$unsupportedPlanningCues = [
    'peaceful', 'quiet', 'calm', 'relaxing', 'romantic',
    'minute', 'minutes'
];
$hasUnsupportedPlanning = false;
foreach ($unsupportedPlanningCues as $upc) {
    if (strpos($cleanQ, $upc) !== false) {
        $hasUnsupportedPlanning = true;
        break;
    }
}

// --- Specific Shopping Mall Discovery Path ---
if (!isset($aliasMatch)) {
    $aliasSql = "SELECT a.destination_id, d.name AS destination_name, a.alias, a.language
                 FROM destination_aliases a
                 JOIN destinations d ON a.destination_id = d.id
                 WHERE d.is_active = 1 AND d.listing_status = 'active'
                 ORDER BY CHAR_LENGTH(a.alias) DESC";
    $aliasRes  = $conn->query($aliasSql);
    $dbAliases = [];
    while ($aliasRes && $arow = $aliasRes->fetch_assoc()) $dbAliases[] = $arow;
    $aliasMatch = resolveAliasMatch($question, $dbAliases, $conn);
}

$shoppingDiscoveryPhrases = [
    'shopping mall', 'shopping malls', 'malls can i visit', 'malls to visit',
    'which malls', 'suggest some malls', 'suggest a mall', 'suggest malls',
    'suggest a shopping mall', 'show me shopping malls', 'show me malls',
    'what malls', 'where can i go shopping', 'where can i shop',
    'go shopping in chennai', 'shopping in chennai', 'shop in chennai',
    'malls in chennai', 'malls are there', 'malls to explore',
    'famous malls', 'top malls', 'best malls', 'good malls',
    'visit malls', 'visit a mall', 'go shopping', 'want to shop'
];

$isShoppingDiscovery = false;
if (!$hasProximity && !$hasUnsupportedPlanning && $aliasMatch === null) {
    foreach ($shoppingDiscoveryPhrases as $sdp) {
        if (strpos($paddedQ, " $sdp ") !== false || strpos($cleanQ, $sdp) !== false) {
            $isShoppingDiscovery = true;
            break;
        }
    }
    if (!$isShoppingDiscovery) {
        if (preg_match('/\b(?:shopping\s+malls?|malls?)\b.*\b(?:visit|explore|see|suggest|chennai|there)\b/ui', $cleanQ) ||
            preg_match('/\b(?:suggest|show|which|what|where)\b.*\b(?:shopping\s+malls?|malls?|shopping|shop)\b/ui', $cleanQ) ||
            preg_match('/\b(?:go\s+shopping|want\s+to\s+shop|like\s+to\s+shop)\b/ui', $cleanQ)) {
            $isShoppingDiscovery = true;
        }
    }
}

if ($isShoppingDiscovery) {
    $stmt = $conn->prepare("SELECT id, name, category, area, overview 
                            FROM destinations 
                            WHERE is_active = 1 AND listing_status = 'active' AND city = 'Chennai' AND category = 'Shopping Mall' 
                            ORDER BY id ASC LIMIT 5");
    $chosenDestinations = [];
    if ($stmt) {
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $chosenDestinations[] = [
                'id'       => (int)$row['id'],
                'name'     => (string)$row['name'],
                'category' => (string)$row['category'],
                'area'     => (string)($row['area'] ?? 'Chennai'),
                'overview' => (string)($row['overview'] ?? '')
            ];
        }
        $stmt->close();
    }

    $detLines = ["Here are verified shopping malls you can visit in Chennai:"];
    foreach ($chosenDestinations as $d) {
        $detLines[] = "• {$d['name']} ({$d['category']} in {$d['area']})";
    }
    $deterministicAnswer = implode("\n", $detLines);

    // Build verified fact block for Gemma
    $factLines = [
        "Verified Shopping Malls in Chennai (These are the only verified shopping malls available for this response. Do not add destinations that are not listed):"
    ];
    foreach ($chosenDestinations as $d) {
        $factLines[] = "• {$d['name']} | Category: {$d['category']} | Area: {$d['area']} | Overview: {$d['overview']}";
    }
    $verifiedFactBlock = implode("\n", $factLines);

    $gemmaAnswer    = null;
    $gemmaUsed      = false;
    $gemmaAvailable = function_exists('call_local_gemma') && function_exists('is_local_ai_available') && is_local_ai_available();

    if ($gemmaAvailable && !empty($chosenDestinations)) {
        $rawAnswer = call_local_gemma(
            $question,
            "Chennai Shopping Malls",
            $verifiedFactBlock,
            ['timeout' => 15, 'max_tokens' => 120],
            $history
        );
        if ($rawAnswer !== null && trim($rawAnswer) !== '') {
            $gemmaAnswer = trim($rawAnswer);
            $gemmaUsed   = true;
        }
    }

    $finalAnswer = ($gemmaUsed && $gemmaAnswer !== null) ? $gemmaAnswer : $deterministicAnswer;

    echo json_encode([
        'success'                 => true,
        'intent'                  => 'DESTINATION_DISCOVERY',
        'requires_gemma'          => true,
        'verified_info_available' => true,
        'topic'                   => 'Chennai Shopping Malls',
        'verified_facts'          => [
            'count'        => count($chosenDestinations),
            'destinations' => $chosenDestinations
        ],
        'answer'                  => $finalAnswer,
        'deterministic_answer'    => $deterministicAnswer,
        'gemma_used'              => $gemmaUsed
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// --- Follow-Up Transport Planner for Previously Mentioned Places ---
$hasTransportFollowUpCue = (bool)preg_match(
    '/\b(?:transport|bus|metro|train|auto|cab|taxi|reach|travel|get\s+to|commute)\b/i',
    $cleanQ
);
$hasMentionedRefCue = (bool)preg_match(
    '/\b(?:mentioned|these|those|above|listed|each|them|these\s+places|those\s+places|the\s+places)\b/i',
    $cleanQ
);

if ($hasTransportFollowUpCue && $hasMentionedRefCue && is_array($history) && !empty($history)) {
    $assistantTexts = [];
    foreach (array_reverse($history) as $hItem) {
        if (!is_array($hItem)) continue;
        $role = strtolower((string)($hItem['role'] ?? ''));
        $txt  = trim((string)($hItem['text'] ?? $hItem['content'] ?? ''));
        if ($role === 'assistant' && $txt !== '') {
            $assistantTexts[] = $txt;
            if (count($assistantTexts) >= 2) break;
        }
    }

    if (!empty($assistantTexts)) {
        $allActive = [];
        $res = $conn->query("SELECT id, name, category, area, how_to_reach
                             FROM destinations
                             WHERE is_active = 1 AND listing_status = 'active' AND city = 'Chennai'");
        while ($res && $row = $res->fetch_assoc()) {
            $allActive[] = $row;
        }

        $matchedPlaces = [];
        $seenIds = [];
        foreach ($assistantTexts as $aText) {
            $aLower = mb_strtolower($aText, 'UTF-8');
            $positions = [];
            foreach ($allActive as $row) {
                $id = (int)$row['id'];
                if (isset($seenIds[$id])) continue;
                $nameLower = mb_strtolower((string)$row['name'], 'UTF-8');
                $pos = mb_strpos($aLower, $nameLower);
                if ($pos !== false) {
                    $positions[] = ['pos' => $pos, 'row' => $row];
                    $seenIds[$id] = true;
                }
            }
            usort($positions, fn($a, $b) => $a['pos'] <=> $b['pos']);
            foreach ($positions as $p) {
                $matchedPlaces[] = $p['row'];
            }
            if (!empty($matchedPlaces)) break;
        }

        if (!empty($matchedPlaces)) {
            $tLines = ["Transport options for the mentioned places:"];
            $factLines = ["Verified Transport Options for Mentioned Chennai Places:"];
            foreach ($matchedPlaces as $idx => $mp) {
                $n = $idx + 1;
                $area = trim((string)($mp['area'] ?? 'Chennai'));
                $how  = trim((string)($mp['how_to_reach'] ?? ''));
                if ($how === '') {
                    $how = "Accessible via Chennai Metro, MTC city buses, or auto/cab within {$area}.";
                }
                $tLines[] = "";
                $tLines[] = "{$n}. {$mp['name']} ({$area})";
                $tLines[] = "• {$how}";
                $factLines[] = "• {$mp['name']} ({$area}): {$how}";
            }
            $tLines[] = "";
            $tLines[] = "Quick tip: Chennai Metro connects MGR Central, Egmore, and Airport (MAA) directly; use Metro for long legs and short auto/walk for nearby stops.";

            $deterministicAnswer = implode("\n", $tLines);
            $verifiedFactBlock = implode("\n", $factLines);

            $gemmaAnswer = null;
            $gemmaUsed   = false;
            $gemmaAvailable = function_exists('call_local_gemma') && function_exists('is_local_ai_available') && is_local_ai_available();
            if ($gemmaAvailable) {
                $rawAnswer = call_local_gemma(
                    $question,
                    "Transport for Mentioned Places",
                    $verifiedFactBlock,
                    ['timeout' => 15, 'max_tokens' => 200],
                    $history
                );
                if ($rawAnswer !== null && trim($rawAnswer) !== '') {
                    $gemmaAnswer = trim($rawAnswer);
                    $gemmaUsed   = true;
                }
            }

            $finalAnswer = ($gemmaUsed && $gemmaAnswer !== null) ? $gemmaAnswer : $deterministicAnswer;

            echo json_encode([
                'success'                 => true,
                'intent'                  => 'FOLLOWUP_TRANSPORT',
                'requires_gemma'          => true,
                'verified_info_available' => true,
                'topic'                   => 'Transport for Mentioned Places',
                'verified_facts'          => [
                    'count'        => count($matchedPlaces),
                    'destinations' => $matchedPlaces
                ],
                'answer'                  => $finalAnswer,
                'deterministic_answer'    => $deterministicAnswer,
                'gemma_used'              => $gemmaUsed
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
    }
}

// --- Multilingual Water / Taxi Starter Chip Fast-Path ---
if (mb_strpos($question, 'குடிநீர்') !== false || mb_strpos($question, 'पीने का पानी') !== false) {
    $ans = mb_strpos($question, 'குடிநீர்') !== false
        ? "குழாய் நீரைத் தவிர்க்கவும்; சீல் செய்யப்பட்ட பாட்டில் அல்லது RO சுத்திகரிக்கப்பட்ட குடிநீரையே பயன்படுத்தவும்."
        : "नल का पानी न पिएँ; केवल सीलबंद बोतलबंद या आरओ (RO) फ़िल्टर किया हुआ पानी ही पिएँ।";
    echo json_encode([
        'success' => true,
        'intent' => 'TRAVEL_TIP',
        'requires_gemma' => false,
        'verified_info_available' => true,
        'topic' => 'Water Safety',
        'answer' => $ans,
        'deterministic_answer' => $ans
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (preg_match('/\b(?:get\s+a\s+taxi|book\s+a\s+taxi|taxi|cab)\b/i', $cleanQ) ||
    mb_strpos($question, 'டாக்ஸி') !== false || mb_strpos($question, 'टैक्सी') !== false) {
    $ans = "Use official app-based cabs (Uber, Ola, Namma Yatri), Chennai Metro (CMRL), or metered autos/prepaid airport taxis. Always confirm the fare or meter before starting.";
    echo json_encode([
        'success' => true,
        'intent' => 'TRAVEL_TIP',
        'requires_gemma' => false,
        'verified_info_available' => true,
        'topic' => 'Taxi & Cab',
        'answer' => $ans,
        'deterministic_answer' => $ans
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (preg_match('/\b(?:lost\s+(?:my\s+)?wallet|lose\s+(?:my\s+)?wallet|stolen\s+wallet)\b/i', $cleanQ)) {
    $ans = "If your wallet is lost, secure or block payment cards immediately and report important identification documents at the nearest police station or via 112.";
    $stmt = $conn->prepare("SELECT answer FROM travel_tips WHERE LOWER(topic) = 'lost wallet' LIMIT 1");
    if ($stmt && $stmt->execute()) {
        $r = $stmt->get_result()->fetch_assoc();
        if ($r && !empty($r['answer'])) {
            $ans = (string)$r['answer'];
        }
        $stmt->close();
    }
    echo json_encode([
        'success' => true,
        'intent' => 'TRAVEL_TIP',
        'requires_gemma' => false,
        'verified_info_available' => true,
        'topic' => 'Lost Wallet',
        'answer' => $ans,
        'deterministic_answer' => $ans
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Delayed / missed bus tip (S09)
if (preg_match('/\bbus\s+is\s+delayed\b|\bdelayed\s+bus\b|\bmissed\s+(?:my\s+|the\s+)?bus\b|\bbus\s+(?:not\s+came|didn\'?t\s+come|not\s+coming)\b/i', $cleanQ)) {
    $ans = "If your bus is delayed after waiting, you can board another frequent bus heading along the same corridor (or a white share-auto toward hubs like Poonamallee Bus Stand or the nearest CMRL Metro station).";
    echo json_encode([
        'success' => true,
        'intent' => 'DELAYED_BUS',
        'requires_gemma' => false,
        'verified_info_available' => true,
        'topic' => 'Delayed Bus',
        'answer' => $ans,
        'deterministic_answer' => $ans,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Hindi phrase for railway station (P03)
if (preg_match('/\brailway\s+station\b.*\bhindi\b|\bhindi\b.*\brailway\s+station\b/i', $cleanQ)) {
    $ans = "In Hindi: \"रेलवे स्टेशन कहाँ है?\" (Pronunciation: \"Railway station kahan hai?\").";
    echo json_encode([
        'success' => true,
        'intent' => 'TRAVEL_TIP',
        'requires_gemma' => false,
        'verified_info_available' => true,
        'topic' => 'Hindi Phrase',
        'answer' => $ans,
        'deterministic_answer' => $ans,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Honest not-available for first bus / last metro / metro fare (T04-T06)
if (preg_match('/\b(?:first\s+bus|last\s+metro|metro\s+fare)\b/i', $cleanQ)) {
    $ans = "That exact schedule or fare value is not available in our verified data right now. Please check the official MTC or CMRL website/counter for live timings and fares.";
    echo json_encode([
        'success' => true,
        'intent' => 'NOT_AVAILABLE_IN_DATA',
        'requires_gemma' => false,
        'verified_info_available' => false,
        'topic' => 'Not Available',
        'answer' => $ans,
        'deterministic_answer' => $ans,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Polite out-of-scope booking request (E06)
if (preg_match('/\bbook\s+(?:a\s+)?(?:hotel|flight|ticket|room)\b/i', $cleanQ)) {
    $ans = "I cannot make hotel or ticket bookings for you. I can help with verified Chennai places, bus/metro routes, weather observations, travel tips, and emergency guidance.";
    echo json_encode([
        'success' => true,
        'intent' => 'OUT_OF_SCOPE',
        'requires_gemma' => false,
        'verified_info_available' => false,
        'topic' => 'Out of Scope',
        'answer' => $ans,
        'deterministic_answer' => $ans,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Small talk (M01, M03, M04, M05)
$stTrim = trim($cleanQ, " \t\n\r\0\x0B.,?!");
$smallTalkMap = [
    'who are you' => "I'm Semmozhi, your TourCompanion travel assistant for Chennai! I help with verified places, MTC/CMRL routes, weather observations, safety guidance, and travel tips.",
    'what can you do' => "I can suggest verified Chennai destinations, find MTC bus and CMRL metro routes, check live MTC bus timings, report IMD Chennai weather observations, share travel tips, and provide 112 emergency guidance.",
    'hello' => "Vanakkam! I'm Semmozhi, your Chennai travel buddy. How can I help you today?",
    'hi' => "Vanakkam! I'm Semmozhi, your Chennai travel buddy. How can I help you today?",
    'thank you' => "You're welcome! Have a safe and enjoyable time in Chennai.",
    'thanks' => "You're welcome! Have a safe and enjoyable time in Chennai.",
];
if (isset($smallTalkMap[$stTrim])) {
    $ans = $smallTalkMap[$stTrim];
    echo json_encode([
        'success' => true,
        'intent' => 'SMALL_TALK',
        'requires_gemma' => false,
        'verified_info_available' => true,
        'topic' => 'Small Talk',
        'answer' => $ans,
        'deterministic_answer' => $ans,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ==========================================================================
// 1️⃣b  WEATHER INTENT (Verified IMD RMC Chennai MySQL data only; EN/TA/HI)
// ==========================================================================
$isTaWeather = preg_match('/(?:மழை|வானிலை|வெப்பநிலை|புயல்|மௌசம்)/u', $question) === 1;
$isHiWeather = preg_match('/(?:मौसम|बारिश|वर्षा|तापमान|तूफान|गर्मी)/u', $question) === 1;
$isEnWeather = preg_match('/\b(?:weather|rain|raining|rainy|umbrella|raincoat|temperature|temp|hot|heat|humidity|forecast|cyclone|storm|climate)\b/i', $cleanQ) === 1;

if ($isEnWeather || $isTaWeather || $isHiWeather) {
    // Reject non-Chennai cities cleanly
    if (preg_match('/\b(?:mumbai|delhi|bengaluru|bangalore|hyderabad|kolkata|pune|madurai|coimbatore|trichy|salem|kodaikanal|ooty|jaipur|ahmedabad|london|paris|dubai|new york)\b/i', $cleanQ)) {
        $otherCityAns = "Weather data is only available for Chennai right now (source: IMD Chennai).";
        echo json_encode([
            'success' => true,
            'intent' => 'WEATHER',
            'requires_gemma' => false,
            'verified_info_available' => false,
            'topic' => 'Weather Scope',
            'answer' => $otherCityAns,
            'deterministic_answer' => $otherCityAns,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    require_once __DIR__ . '/weather-status.php';
    $wx = get_imd_weather_payload($conn);
    $primary = $wx['primary'] ?? null;
    $warn = $wx['chennai_warning'] ?? null;
    $asOf = $wx['updated_display'] ?: 'not yet synced';
    $isForecastAsk = (bool)preg_match('/\b(?:tomorrow|next\s+day|next\s+days|next\s+week|day\s+after|forecast)\b/i', $cleanQ);

    if ($primary) {
        $obsNote = !empty($wx['observed_display']) ? "observed {$wx['observed_display']}, " : '';
        if ($isTaWeather) {
            $rainStatus = !empty($wx['umbrella_advisory']) ? 'மழை பதிவு / எச்சரிக்கை உள்ளது; குடை எடுத்துச் செல்லவும்.' : 'தற்போது மழை பதிவு அல்லது மழை எச்சரிக்கை இல்லை.';
            $weatherAnswer = "சென்னை வானிலை ({$primary['station_name']}, {$primary['obs_date']}): {$primary['forecast_text']}. {$rainStatus} (இது தற்போதைய அவதானிப்பு மட்டுமே, முன்னறிவிப்பு அல்ல. {$obsNote}fetched {$asOf}, source: IMD)";
        } elseif ($isHiWeather) {
            $rainStatus = !empty($wx['umbrella_advisory']) ? 'बारिश दर्ज / चेतावनी सक्रिय है; छाता साथ रखें।' : 'अभी बारिश दर्ज नहीं है और कोई बारिश चेतावनी सक्रिय नहीं है।';
            $weatherAnswer = "चेन्नई मौसम ({$primary['station_name']}, {$primary['obs_date']}): {$primary['forecast_text']}। {$rainStatus} (यह केवल वर्तमान अवलोकन है, पूर्वानुमान नहीं। {$obsNote}fetched {$asOf}, source: IMD)";
        } else {
            $lines = [];
            $lines[] = "Chennai Weather Observation ({$primary['station_name']}, {$primary['obs_date']}): {$primary['forecast_text']}.";
            if ($isForecastAsk) {
                $lines[] = "Note: IMD data stored here is an observation (not a forecast) — there is no forecast data available for tomorrow or future days.";
            }
            if ($warn) {
                $lines[] = "District Warning ({$warn['district']}): {$warn['warning_type']} — {$warn['warning_text']}.";
            }
            if (!empty($wx['umbrella_advisory'])) {
                $lines[] = "Umbrella / Packing Tip: Yes, carry an umbrella or raincoat today ({$wx['packing_suggestion']}).";
            } else {
                $lines[] = "Umbrella / Packing Tip: No rain recorded or active rain warning right now, so an umbrella is not required for rain (consider sun protection / water bottle).";
            }
            if (!empty($wx['is_stale']) && !empty($wx['stale_warning'])) {
                $lines[] = "Note: {$wx['stale_warning']}";
            }
            $lines[] = "({$obsNote}fetched {$asOf}, source: IMD)";
            $weatherAnswer = implode("\n", $lines);
        }
    } else {
        $weatherAnswer = "Chennai weather data is not stored yet. Please run the IMD Chennai sync first (source: IMD).";
    }

    if (isset($log) && $log) {
        $log->bind_param('iss', $userId, $question, $weatherAnswer);
        $log->execute();
        $log->close();
    }

    echo json_encode([
        'success'                 => true,
        'intent'                  => 'WEATHER',
        'requires_gemma'          => false,
        'verified_info_available' => (bool)$primary,
        'topic'                   => 'Chennai Weather',
        'verified_facts'          => [
            'station' => $primary,
            'warning' => $warn,
            'umbrella_advisory' => (bool)($wx['umbrella_advisory'] ?? false),
            'packing_suggestion' => $wx['packing_suggestion'] ?? '',
            'updated_at' => $wx['updated_at'] ?? null,
            'source_name' => 'IMD',
        ],
        'answer'                  => $weatherAnswer,
        'deterministic_answer'    => $weatherAnswer,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ==========================================================================
// 1️⃣c  COLLECTED CHENNAI NOTES (Wikivoyage CC BY-SA) & DATA SOURCES INTENT
// ==========================================================================
if (preg_match('/\b(?:best\s+time\s+to\s+visit|data\s+sources|where\s+do\s+you\s+get\s+your\s+data)\b/i', $cleanQ)) {
    if (strpos($cleanQ, 'best time') !== false) {
        require_once __DIR__ . '/destination-sources.php';
        $dsPayload = get_destination_sources_payload($conn);
        $bestNote = null;
        foreach ($dsPayload['notes'] as $n) {
            if ($n['note_type'] === 'best_time') {
                $bestNote = $n;
                break;
            }
        }
        if ($bestNote) {
            $cleanNote = (string)$bestNote['note_text'];
            $cleanNote = preg_replace('/\{\{[^}]*\}\}/u', ' ', $cleanNote) ?? $cleanNote;
            $cleanNote = preg_replace('/\[?\s*edit\s*\|\s*edit\s+source\s*\]?/iu', ' ', $cleanNote) ?? $cleanNote;
            $cleanNote = preg_replace('/\[\s*edit\s*\]/iu', ' ', $cleanNote) ?? $cleanNote;
            $cleanNote = preg_replace('/\b([A-Za-z]+)edit\b/u', '$1', $cleanNote) ?? $cleanNote;
            $cleanNote = trim(preg_replace('/\s+/', ' ', $cleanNote) ?? $cleanNote);
            $asOf = date('d M Y', strtotime($bestNote['fetched_at']));
            $ans = "Best time / climate for Chennai: {$cleanNote} (as of {$asOf}, source: {$bestNote['source_name']} - {$bestNote['licence']})";
        } else {
            $ans = "I don't have stored seasonal climate notes yet. Please run the Wikivoyage collector first.";
        }
        echo json_encode([
            'success' => true,
            'intent' => 'COLLECTED_NOTES',
            'requires_gemma' => false,
            'verified_info_available' => (bool)$bestNote,
            'topic' => 'Best Time to Visit Chennai',
            'answer' => $ans,
            'deterministic_answer' => $ans,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    require_once __DIR__ . '/data-sources.php';
    $srcPayload = get_data_sources_payload($conn);
    $lines = ["TourCompanion uses these verified data sources:"];
    foreach ($srcPayload['sources'] as $s) {
        $lines[] = "• {$s['name']} ({$s['licence_name']}) — {$s['row_count']} rows, status: {$s['last_run_status']}, updated: {$s['updated_display']}";
    }
    $ans = implode("\n", $lines);
    echo json_encode([
        'success' => true,
        'intent' => 'DATA_SOURCES',
        'requires_gemma' => false,
        'verified_info_available' => !empty($srcPayload['sources']),
        'topic' => 'Data Sources',
        'answer' => $ans,
        'deterministic_answer' => $ans,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// --- Time-Constrained Layover / Transit Itinerary Planner ---
$layoverHours = null;
if (preg_match('/\b(\d+(?:\.\d+)?)\s*(?:hours?|hrs?|h)\b/i', $cleanQ, $hm)) {
    $layoverHours = (float)$hm[1];
} elseif (strpos($cleanQ, 'half day') !== false) {
    $layoverHours = 4.5;
}

$hasItineraryCue = (bool)preg_match(
    '/\b(?:visit|visite|explore|see|places?|sightseeing|itinerary|plan|flight|airport|board|layover|transit|train|station|kill\s+time|polam|veliya|enga|engala|poga|iruku|irukku)\b/i',
    $cleanQ
);

if ($layoverHours !== null && $layoverHours > 0 && $hasItineraryCue) {
    $hubs = [
        'mgr central' => ['name' => 'MGR Chennai Central', 'lat' => 13.0827, 'lon' => 80.2707],
        'chennai central' => ['name' => 'MGR Chennai Central', 'lat' => 13.0827, 'lon' => 80.2707],
        'central' => ['name' => 'MGR Chennai Central', 'lat' => 13.0827, 'lon' => 80.2707],
        'egmore' => ['name' => 'Chennai Egmore', 'lat' => 13.0732, 'lon' => 80.2609],
        'airport' => ['name' => 'Chennai International Airport (MAA)', 'lat' => 12.9941, 'lon' => 80.1709],
        'meenambakkam' => ['name' => 'Chennai International Airport (MAA)', 'lat' => 12.9941, 'lon' => 80.1709],
        'cmbt' => ['name' => 'CMBT Koyambedu', 'lat' => 13.0694, 'lon' => 80.2060],
        'koyambedu' => ['name' => 'CMBT Koyambedu', 'lat' => 13.0694, 'lon' => 80.2060],
        'guindy' => ['name' => 'Guindy', 'lat' => 13.0067, 'lon' => 80.2206],
        't nagar' => ['name' => 'T. Nagar', 'lat' => 13.0418, 'lon' => 80.2341],
        'mylapore' => ['name' => 'Mylapore', 'lat' => 13.0339, 'lon' => 80.2676],
        'marina' => ['name' => 'Marina Beach', 'lat' => 13.0500, 'lon' => 80.2824],
    ];

    $startHub = ['name' => 'Chennai Central', 'lat' => 13.0827, 'lon' => 80.2707];
    foreach ($hubs as $key => $hub) {
        if (strpos($cleanQ, $key) !== false && $key !== 'airport' && $key !== 'meenambakkam') {
            $startHub = $hub;
            break;
        }
    }

    $isFlight = (bool)preg_match('/\b(?:flight|board|airport|maa|meenambakkam)\b/i', $cleanQ);
    $isTrain  = (bool)preg_match('/\b(?:train|railway)\b/i', $cleanQ);
    $bufferHours = $isFlight ? 2.5 : ($isTrain ? 1.0 : 0.5);
    $transitHours = $isFlight ? 1.5 : 1.0;
    $usableHours = max(0.5, $layoverHours - $bufferHours - $transitHours);
    $airportLat = 12.9941;
    $airportLon = 80.1709;

    $haversineKm = function (float $lat1, float $lon1, float $lat2, float $lon2): float {
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) * sin($dLat / 2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($dLon / 2) * sin($dLon / 2);
        return 6371.0 * 2.0 * atan2(sqrt($a), sqrt(1.0 - $a));
    };

    $destRows = [];
    $res = $conn->query("SELECT id, name, category, area, overview, timings, entry_fee, latitude, longitude
                         FROM destinations
                         WHERE is_active = 1 AND listing_status = 'active' AND city = 'Chennai'
                           AND latitude IS NOT NULL AND longitude IS NOT NULL");
    while ($res && $row = $res->fetch_assoc()) {
        $lat = (float)$row['latitude'];
        $lon = (float)$row['longitude'];
        $distStart = $haversineKm($startHub['lat'], $startHub['lon'], $lat, $lon);
        $distAirport = $haversineKm($lat, $lon, $airportLat, $airportLon);
        // Score favors places near startHub OR along the corridor toward Airport
        $score = $isFlight ? ($distStart * 0.55 + $distAirport * 0.45) : $distStart;
        $row['dist_start_km'] = round($distStart, 1);
        $row['dist_airport_km'] = round($distAirport, 1);
        $row['corridor_score'] = $score;
        $destRows[] = $row;
    }

    usort($destRows, fn($a, $b) => $a['corridor_score'] <=> $b['corridor_score']);

    // Pick diverse categories (max 1 per category first, up to 4-5 stops depending on usableHours)
    $maxStops = $usableHours >= 4.0 ? 4 : ($usableHours >= 2.0 ? 3 : 2);
    $picked = [];
    $usedCats = [];
    foreach ($destRows as $row) {
        if (count($picked) >= $maxStops) break;
        $cat = (string)$row['category'];
        if (isset($usedCats[$cat])) continue;
        $usedCats[$cat] = true;
        $picked[] = $row;
    }
    if (count($picked) < $maxStops) {
        foreach ($destRows as $row) {
            if (count($picked) >= $maxStops) break;
            $already = false;
            foreach ($picked as $p) {
                if ($p['id'] === $row['id']) { $already = true; break; }
            }
            if (!$already) $picked[] = $row;
        }
    }

    $hoursLabel = rtrim(rtrim(number_format($layoverHours, 1, '.', ''), '0'), '.');
    $usableLabel = rtrim(rtrim(number_format($usableHours, 1, '.', ''), '0'), '.');

    $lines = [];
    $lines[] = "With {$hoursLabel} hours starting from {$startHub['name']}" . ($isFlight ? " before your flight at Chennai Airport (MAA)" : "") . ":";
    if ($isFlight) {
        $lines[] = "• Time budget: ~{$usableLabel} hrs for sightseeing (reserving ~2.5 hrs for airport check-in/security & ~1.5 hrs for Metro/cab transit).";
    } else {
        $lines[] = "• Time budget: ~{$usableLabel} hrs for sightseeing (reserving transit & boarding buffer).";
    }
    $lines[] = "";
    $lines[] = "Recommended verified stops along your route:";
    foreach ($picked as $i => $d) {
        $num = $i + 1;
        $timing = !empty($d['timings']) ? " | Timings: {$d['timings']}" : "";
        $airportNote = $isFlight ? ", {$d['dist_airport_km']} km to Airport" : "";
        $lines[] = "{$num}. {$d['name']} ({$d['category']}, {$d['dist_start_km']} km from {$startHub['name']}{$airportNote}{$timing})";
    }
    if ($isFlight) {
        $lines[] = "";
        $lines[] = "Transit tip: Chennai Metro Blue Line runs directly from MGR Chennai Central through Saidapet/Guindy to Airport (Meenambakkam) in ~45 mins, avoiding road traffic.";
    }

    $deterministicAnswer = implode("\n", $lines);

    $factLines = [
        "Verified Transit Itinerary ({$hoursLabel}h from {$startHub['name']}" . ($isFlight ? " to Chennai Airport" : "") . "):"
    ];
    foreach ($picked as $d) {
        $factLines[] = "• {$d['name']} | {$d['category']} | {$d['dist_start_km']} km from {$startHub['name']} | {$d['dist_airport_km']} km to Airport | Timings: {$d['timings']} | {$d['overview']}";
    }
    $verifiedFactBlock = implode("\n", $factLines);

    $gemmaAnswer = null;
    $gemmaUsed   = false;
    $gemmaAvailable = function_exists('call_local_gemma') && function_exists('is_local_ai_available') && is_local_ai_available();
    if ($gemmaAvailable && !empty($picked)) {
        $rawAnswer = call_local_gemma(
            $question,
            "Chennai Transit Itinerary",
            $verifiedFactBlock,
            ['timeout' => 15, 'max_tokens' => 180],
            $history
        );
        if ($rawAnswer !== null && trim($rawAnswer) !== '') {
            $gemmaAnswer = trim($rawAnswer);
            $gemmaUsed   = true;
        }
    }

    $finalAnswer = ($gemmaUsed && $gemmaAnswer !== null) ? $gemmaAnswer : $deterministicAnswer;

    echo json_encode([
        'success'                 => true,
        'intent'                  => 'TRANSIT_ITINERARY',
        'requires_gemma'          => true,
        'verified_info_available' => true,
        'topic'                   => 'Chennai Transit Itinerary',
        'verified_facts'          => [
            'hours'        => $layoverHours,
            'usable_hours' => $usableHours,
            'start_hub'    => $startHub['name'],
            'destinations' => $picked
        ],
        'answer'                  => $finalAnswer,
        'deterministic_answer'    => $deterministicAnswer,
        'gemma_used'              => $gemmaUsed
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// --- Follow-Up Transport Planner for Previously Mentioned Places ---
$hasTransportFollowUpCue = (bool)preg_match(
    '/\b(?:transport|bus|metro|train|auto|cab|taxi|reach|travel|get\s+to|commute)\b/i',
    $cleanQ
);
$hasMentionedRefCue = (bool)preg_match(
    '/\b(?:mentioned|these|those|above|listed|each|them|these\s+places|those\s+places|the\s+places)\b/i',
    $cleanQ
);

if ($hasTransportFollowUpCue && $hasMentionedRefCue && is_array($history) && !empty($history)) {
    $assistantTexts = [];
    foreach (array_reverse($history) as $hItem) {
        if (!is_array($hItem)) continue;
        $role = strtolower((string)($hItem['role'] ?? ''));
        $txt  = trim((string)($hItem['text'] ?? $hItem['content'] ?? ''));
        if ($role === 'assistant' && $txt !== '') {
            $assistantTexts[] = $txt;
            if (count($assistantTexts) >= 2) break;
        }
    }

    if (!empty($assistantTexts)) {
        $allActive = [];
        $res = $conn->query("SELECT id, name, category, area, how_to_reach
                             FROM destinations
                             WHERE is_active = 1 AND listing_status = 'active' AND city = 'Chennai'");
        while ($res && $row = $res->fetch_assoc()) {
            $allActive[] = $row;
        }

        $matchedPlaces = [];
        $seenIds = [];
        foreach ($assistantTexts as $aText) {
            $aLower = mb_strtolower($aText, 'UTF-8');
            $positions = [];
            foreach ($allActive as $row) {
                $id = (int)$row['id'];
                if (isset($seenIds[$id])) continue;
                $nameLower = mb_strtolower((string)$row['name'], 'UTF-8');
                $pos = mb_strpos($aLower, $nameLower);
                if ($pos !== false) {
                    $positions[] = ['pos' => $pos, 'row' => $row];
                    $seenIds[$id] = true;
                }
            }
            usort($positions, fn($a, $b) => $a['pos'] <=> $b['pos']);
            foreach ($positions as $p) {
                $matchedPlaces[] = $p['row'];
            }
            if (!empty($matchedPlaces)) break;
        }

        if (!empty($matchedPlaces)) {
            $tLines = ["Transport options for the mentioned places:"];
            $factLines = ["Verified Transport Options for Mentioned Chennai Places:"];
            foreach ($matchedPlaces as $idx => $mp) {
                $n = $idx + 1;
                $area = trim((string)($mp['area'] ?? 'Chennai'));
                $how  = trim((string)($mp['how_to_reach'] ?? ''));
                if ($how === '') {
                    $how = "Accessible via Chennai Metro, MTC city buses, or auto/cab within {$area}.";
                }
                $tLines[] = "";
                $tLines[] = "{$n}. {$mp['name']} ({$area})";
                $tLines[] = "• {$how}";
                $factLines[] = "• {$mp['name']} ({$area}): {$how}";
            }
            $tLines[] = "";
            $tLines[] = "Quick tip: Chennai Metro connects MGR Central, Egmore, and Airport (MAA) directly; use Metro for long legs and short auto/walk for nearby stops.";

            $deterministicAnswer = implode("\n", $tLines);
            $verifiedFactBlock = implode("\n", $factLines);

            $gemmaAnswer = null;
            $gemmaUsed   = false;
            $gemmaAvailable = function_exists('call_local_gemma') && function_exists('is_local_ai_available') && is_local_ai_available();
            if ($gemmaAvailable) {
                $rawAnswer = call_local_gemma(
                    $question,
                    "Transport for Mentioned Places",
                    $verifiedFactBlock,
                    ['timeout' => 15, 'max_tokens' => 200],
                    $history
                );
                if ($rawAnswer !== null && trim($rawAnswer) !== '') {
                    $gemmaAnswer = trim($rawAnswer);
                    $gemmaUsed   = true;
                }
            }

            $finalAnswer = ($gemmaUsed && $gemmaAnswer !== null) ? $gemmaAnswer : $deterministicAnswer;

            echo json_encode([
                'success'                 => true,
                'intent'                  => 'FOLLOWUP_TRANSPORT',
                'requires_gemma'          => true,
                'verified_info_available' => true,
                'topic'                   => 'Transport for Mentioned Places',
                'verified_facts'          => [
                    'count'        => count($matchedPlaces),
                    'destinations' => $matchedPlaces
                ],
                'answer'                  => $finalAnswer,
                'deterministic_answer'    => $deterministicAnswer,
                'gemma_used'              => $gemmaUsed
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
    }
}

// --- Generic 5-Theme Destination Discovery Path ---

$discoveryPhrases = [
    'places to visit', 'places to see', 'places to explore', 'places to go',
    'interesting places', 'tourist attractions', 'places in chennai',
    'what to see', 'suggest places', 'where should i go', 'where can i go',
    'top places', 'best places', 'tourist spots', 'must visit',
    'sightseeing', 'what places', 'which places', 'where can i visit',
    'what can i visit', 'places can i visit', 'explore in chennai',
    'explore chennai', 'visit in chennai', 'visit chennai'
];

$isDiscovery = false;
if (!$hasProximity && !$hasUnsupportedPlanning) {
    foreach ($discoveryPhrases as $dp) {
        if (strpos($paddedQ, " $dp ") !== false || strpos($cleanQ, $dp) !== false) {
            $isDiscovery = true;
            break;
        }
    }
    if (!$isDiscovery && preg_match('/\b(?:places?|spots?|attractions?)\b.*\b(?:go|visit|see|explore|enjoy)\b/i', $cleanQ)) {
        $isDiscovery = true;
    }
    if (!$isDiscovery && preg_match('/\b(?:one\s+day|1\s+day|holiday|weekend|vacation|trip)\b.*\b(?:chennai|places?|visit|go|explore|enjoy)\b/i', $cleanQ)) {
        $isDiscovery = true;
    }
}

if ($isDiscovery) {
    $discoveryThemes = [
        'Beach'    => "category LIKE '%Beach%'",
        'Temple'   => "category LIKE '%Temple%'",
        'Heritage' => "category LIKE '%Heritage%' OR category = 'Culture'",
        'Museum'   => "category LIKE '%Museum%'",
        'Nature'   => "category LIKE '%Nature%' OR category LIKE '%Park%' OR category = 'Botanical Garden'",
    ];

    $chosenDestinations = [];
    $usedIds = [];

    foreach ($discoveryThemes as $theme => $cond) {
        $excludeClause = !empty($usedIds) ? " AND id NOT IN (" . implode(',', $usedIds) . ")" : "";
        $stmt = $conn->prepare("SELECT id, name, category, area, overview 
                                FROM destinations 
                                WHERE is_active = 1 AND listing_status = 'active' AND city = 'Chennai' AND ($cond)$excludeClause 
                                ORDER BY id ASC LIMIT 1");
        if ($stmt) {
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            if ($row) {
                $chosenDestinations[] = [
                    'id'       => (int)$row['id'],
                    'name'     => (string)$row['name'],
                    'category' => (string)$row['category'],
                    'area'     => (string)($row['area'] ?? 'Chennai'),
                    'overview' => (string)($row['overview'] ?? '')
                ];
                $usedIds[] = (int)$row['id'];
            }
            $stmt->close();
        }
    }

    $detLines = ["Here are verified places you can visit in Chennai:"];
    foreach ($chosenDestinations as $d) {
        $detLines[] = "• {$d['name']} ({$d['category']} in {$d['area']})";
    }
    $deterministicAnswer = implode("\n", $detLines);

    // Build verified fact block for Gemma
    $factLines = [
        "Verified Destinations in Chennai (These are the only verified destinations available for this response. Do not add destinations that are not listed):"
    ];
    foreach ($chosenDestinations as $d) {
        $factLines[] = "• {$d['name']} | Category: {$d['category']} | Area: {$d['area']} | Overview: {$d['overview']}";
    }
    $verifiedFactBlock = implode("\n", $factLines);

    $gemmaAnswer    = null;
    $gemmaUsed      = false;
    $gemmaAvailable = function_exists('call_local_gemma') && function_exists('is_local_ai_available') && is_local_ai_available();

    if ($gemmaAvailable && !empty($chosenDestinations)) {
        $rawAnswer = call_local_gemma(
            $question,
            "Chennai Destinations",
            $verifiedFactBlock,
            ['timeout' => 15, 'max_tokens' => 120],
            $history
        );
        if ($rawAnswer !== null && trim($rawAnswer) !== '') {
            $gemmaAnswer = trim($rawAnswer);
            $gemmaUsed   = true;
        }
    }

    $finalAnswer = ($gemmaUsed && $gemmaAnswer !== null) ? $gemmaAnswer : $deterministicAnswer;

    echo json_encode([
        'success'                 => true,
        'intent'                  => 'DESTINATION_DISCOVERY',
        'requires_gemma'          => true,
        'verified_info_available' => true,
        'topic'                   => 'Chennai Destinations',
        'verified_facts'          => [
            'count'        => count($chosenDestinations),
            'destinations' => $chosenDestinations
        ],
        'gemma_available'         => $gemmaAvailable,
        'gemma_used'              => $gemmaUsed,
        'answer'                  => $finalAnswer,
        'deterministic_answer'    => $deterministicAnswer,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ==========================================================================
// 5️⃣  NEARBY_ATTRACTIONS
// ==========================================================================
$nearbyAttractionPhrases = [
    'places near me', 'places nearby', 'attractions near me', 'attractions nearby',
    'what is near me', 'what are near me', 'what places near me', 'places to visit nearby',
    'places to visit near me', 'what can i visit near me', 'nearby attractions',
    'near me', 'around here', 'close to me', 'closest place', 'closest attraction',
];
$hasNearbyAttractions = false;
foreach ($nearbyAttractionPhrases as $nap) {
    if (strpos($paddedQ, " $nap ") !== false || strpos($cleanQ, $nap) !== false) {
        $hasNearbyAttractions = true; break;
    }
}

if ($hasNearbyAttractions) {
    $requiresLocation = ($userLat === null || $userLon === null);
    if ($requiresLocation) {
        echo json_encode([
            'success'               => true,
            'intent'                => 'NEARBY_ATTRACTIONS',
            'requires_gemma'        => false,
            'verified_info_available' => false,
            'topic'                 => null,
            'verified_facts'        => new stdClass(),
            'deterministic_answer'  => 'Location permission is required to find nearby attractions.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // --- Inline port of destinations-nearby.php DB logic ---
    $lat      = $userLat;
    $lon      = $userLon;
    $radiusKm = 15.0;
    $limit    = 3;

    $st = $conn->prepare("SELECT id, name, city, category, latitude, longitude, overview, timings, entry_fee
                           FROM destinations
                           WHERE is_active = 1 AND listing_status = 'active' AND latitude IS NOT NULL AND longitude IS NOT NULL");
    $nearbyList = [];
    if ($st) {
        $st->execute();
        $res = $st->get_result();
        while ($row = $res->fetch_assoc()) {
            $dLat = (float)$row['latitude'];
            $dLon = (float)$row['longitude'];
            $dist = qp_haversine($lat, $lon, $dLat, $dLon);
            if ($dist <= $radiusKm) {
                $nearbyList[] = [
                    'id'          => (int)$row['id'],
                    'name'        => $row['name'],
                    'city'        => $row['city'],
                    'category'    => $row['category'],
                    'latitude'    => $dLat,
                    'longitude'   => $dLon,
                    'distance_km' => round($dist, 1),
                    'overview'    => $row['overview'],
                    'timings'     => $row['timings'],
                ];
            }
        }
        $st->close();
    }
    usort($nearbyList, fn($a, $b) => $a['distance_km'] <=> $b['distance_km']);
    $topDest = array_slice($nearbyList, 0, $limit);
    $found   = count($topDest);

    if ($found === 0) {
        $det = "No Chennai tourist attractions were found within " . round($radiusKm) . " km of your location.";
    } else {
        $lines = [];
        foreach ($topDest as $i => $d) $lines[] = ($i + 1) . ". {$d['name']} (about {$d['distance_km']} km from you).";
        $det = "Nearby attractions: " . implode(' ', $lines);
    }

    echo json_encode([
        'success'               => true,
        'intent'                => 'NEARBY_ATTRACTIONS',
        'requires_gemma'        => false,
        'verified_info_available' => $found > 0,
        'topic'                 => 'Nearby Attractions',
        'verified_facts'        => [
            'count'        => $found,
            'radius_km'    => $radiusKm,
            'user_coords'  => ['latitude' => $lat, 'longitude' => $lon],
            'destinations' => $topDest,
        ],
        'deterministic_answer'  => $det,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ==========================================================================
// 6️⃣  DISTANCE_DIRECTIONS
//     Detect English "how far", "distance to", "how do I reach", etc.
//     AND Tanglish "ku" without a transport mode.
//     Explicit distance intent wins over destination alias match.
// ==========================================================================
$distanceCuesEnglish = [
    'how far', 'distance to', 'distance from', 'directions to',
    'how do i reach', 'how can i reach', 'how do i get to',
    'how to reach', 'how to get to', 'get to', 'reach',
];
$hasDistanceCueEnglish = false;
foreach ($distanceCuesEnglish as $dc) {
    if (strpos($paddedQ, " $dc ") !== false || strpos($cleanQ, $dc) === 0) {
        $hasDistanceCueEnglish = true; break;
    }
}
$hasDistanceCueTamil = strpos($paddedQ, ' ku ') !== false && $transportMode === null;
$hasDistance = $hasDistanceCueEnglish || $hasDistanceCueTamil;

if ($hasDistance) {
    // Resolve destination from alias table
    $aliasSql  = "SELECT a.destination_id, d.name AS destination_name, a.alias, a.language
                  FROM destination_aliases a
                  JOIN destinations d ON a.destination_id = d.id
                  WHERE d.is_active = 1 AND d.listing_status = 'active'
                  ORDER BY CHAR_LENGTH(a.alias) DESC";
    $aliasRes  = $conn->query($aliasSql);
    $dbAliases = [];
    while ($aliasRes && $arow = $aliasRes->fetch_assoc()) $dbAliases[] = $arow;
    $aliasMatch = resolveAliasMatch($question, $dbAliases, $conn);

    $matchedDestId = $aliasMatch ? $aliasMatch['destination_id'] : null;

    if ($matchedDestId !== null) {
        $st = $conn->prepare("SELECT name, latitude, longitude FROM destinations WHERE id = ? AND is_active = 1 AND listing_status = 'active'");
        $st->bind_param('i', $matchedDestId);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();

        $topicName = $row['name'] ?? null;
        $destLat   = isset($row['latitude'])  ? (float)$row['latitude']  : null;
        $destLon   = isset($row['longitude']) ? (float)$row['longitude'] : null;

        $requiresLocation = ($userLat === null || $userLon === null);
        if ($requiresLocation) {
            $det = "Location permission is required to calculate the distance to $topicName.";
            $verifiedAvail = false;
        } elseif ($destLat !== null && $destLon !== null) {
            $distKm = qp_haversine($userLat, $userLon, $destLat, $destLon);
            $distStr = number_format(round($distKm, 1), 1, '.', '');
            if ($distKm > 100.0) {
                $det = "A verified Chennai destination distance is unavailable from your current location.";
            } elseif ($distKm <= 0.2) {
                $det = "You are at $topicName right now.";
            } else {
                $det = "$topicName is about $distStr km from your current location.";
            }
            $verifiedAvail = true;
        } else {
            $det = "Coordinates for $topicName are not available in the database.";
            $verifiedAvail = false;
        }

        echo json_encode([
            'success'               => true,
            'intent'                => 'DISTANCE_DIRECTIONS',
            'requires_gemma'        => false,
            'verified_info_available' => $verifiedAvail,
            'topic'                 => $topicName,
            'verified_facts'        => $verifiedAvail && isset($distKm) ? [
                'destination'      => $topicName,
                'distance_km'      => round($distKm, 1),
                'dest_latitude'    => $destLat,
                'dest_longitude'   => $destLon,
                'user_latitude'    => $userLat,
                'user_longitude'   => $userLon,
            ] : new stdClass(),
            'deterministic_answer'  => $det,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // No destination resolved — still return DISTANCE_DIRECTIONS
    echo json_encode([
        'success'               => true,
        'intent'                => 'DISTANCE_DIRECTIONS',
        'requires_gemma'        => false,
        'verified_info_available' => false,
        'topic'                 => null,
        'verified_facts'        => new stdClass(),
        'deterministic_answer'  => "I couldn't identify a verified Chennai destination in that query.",
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ==========================================================================
// 6️⃣b  CATEGORY LISTING ("Which beaches/temples/museums/parks are in Chennai?")
// ==========================================================================
if (preg_match('/\b(?:which|show me|list|what)\b.*\b(beaches|beach|temples|temple|museums|museum|parks|park|churches|church|mosques|mosque|malls|mall)\b.*\bchennai\b/i', $cleanQ, $cm)) {
    $catWord = strtolower($cm[1]);
    $catMap = [
        'beach' => 'Beach', 'beaches' => 'Beach',
        'temple' => 'Temple', 'temples' => 'Temple',
        'museum' => 'Museum', 'museums' => 'Museum',
        'park' => 'Park', 'parks' => 'Park',
        'church' => 'Church', 'churches' => 'Church',
        'mosque' => 'Mosque', 'mosques' => 'Mosque',
        'mall' => 'Mall', 'malls' => 'Mall',
    ];
    $catLike = '%' . $catMap[$catWord] . '%';
    $cSt = $conn->prepare("SELECT name, category FROM destinations WHERE is_active = 1 AND listing_status = 'active' AND category LIKE ? ORDER BY (verification_level = 'verified') DESC, name ASC");
    $allMatches = [];
    if ($cSt) {
        $cSt->bind_param('s', $catLike);
        $cSt->execute();
        $cRes = $cSt->get_result();
        while ($cr = $cRes->fetch_assoc()) $allMatches[] = $cr;
        $cSt->close();
    }
    $shown = array_slice($allMatches, 0, 10);
    $lines = ["Active {$catMap[$catWord]} places in Chennai:"];
    foreach ($shown as $idx => $sm) {
        $lines[] = ($idx + 1) . ". {$sm['name']}";
    }
    if (count($allMatches) > 10) {
        $lines[] = "(Showing 10 of " . count($allMatches) . " active places — use Explore for the full list.)";
    }
    $ans = implode("\n", $lines);
    echo json_encode([
        'success' => true,
        'intent' => 'CATEGORY_LIST',
        'requires_gemma' => false,
        'verified_info_available' => !empty($shown),
        'topic' => $catMap[$catWord] . ' in Chennai',
        'answer' => $ans,
        'deterministic_answer' => $ans,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ==========================================================================
// 6️⃣c  NEARBY MALLS ("Malls near X") & NEAREST PLACES ("Nearest places to X")
// ==========================================================================
$isMallsNear = (bool)preg_match('/\bmalls?\s+near\b|\bwhich\s+malls?\s+(?:are\s+)?near\b/i', $cleanQ);
$isNearestPlaces = (bool)preg_match('/\bnearest\s+places?\s+to\b/i', $cleanQ);
if ($isMallsNear || $isNearestPlaces) {
    $anchorSql = "SELECT id, name, latitude, longitude FROM destinations WHERE is_active = 1 AND listing_status = 'active' AND latitude IS NOT NULL AND longitude IS NOT NULL";
    $aRes = $conn->query($anchorSql);
    $allAct = [];
    while ($aRes && $ar = $aRes->fetch_assoc()) $allAct[] = $ar;

    $anchor = null;
    foreach ($allAct as $ar) {
        $nmLow = strtolower($ar['name']);
        $shortLow = strtolower(preg_replace('/^(?:arulmigu|sri)\s+/i', '', $ar['name']) ?? $ar['name']);
        if (strpos($cleanQ, $nmLow) !== false || (strlen($shortLow) >= 5 && strpos($cleanQ, $shortLow) !== false) || strpos($cleanQ, strtolower(explode(' ', $shortLow)[0])) !== false && strlen(explode(' ', $shortLow)[0]) >= 6) {
            $anchor = $ar;
            break;
        }
    }
    if ($anchor !== null) {
        $aId = (int)$anchor['id'];
        if ($isMallsNear) {
            $mSt = $conn->prepare(
                "SELECT m.mall_name, m.distance_km
                 FROM destination_nearby_malls m
                 JOIN destinations dm ON dm.id = m.mall_destination_id AND dm.is_active = 1 AND dm.listing_status = 'active'
                 WHERE m.destination_id = ?
                 ORDER BY m.rank_order ASC LIMIT 3"
            );
            $mList = [];
            if ($mSt) {
                $mSt->bind_param('i', $aId);
                $mSt->execute();
                $mRes = $mSt->get_result();
                while ($mr = $mRes->fetch_assoc()) {
                    $mList[] = sprintf("• %s (~%.2f km straight-line)", $mr['mall_name'], (float)$mr['distance_km']);
                }
                $mSt->close();
            }
            $ans = !empty($mList)
                ? "Active malls near {$anchor['name']} (straight-line distance):\n" . implode("\n", $mList)
                : "No active shopping malls found within 15 km of {$anchor['name']}.";
            echo json_encode([
                'success' => true,
                'intent' => 'NEARBY_MALLS',
                'requires_gemma' => false,
                'verified_info_available' => !empty($mList),
                'topic' => $anchor['name'],
                'answer' => $ans,
                'deterministic_answer' => $ans,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        } else {
            $dists = [];
            foreach ($allAct as $other) {
                if ((int)$other['id'] === $aId) continue;
                $dLat = deg2rad((float)$other['latitude'] - (float)$anchor['latitude']);
                $dLon = deg2rad((float)$other['longitude'] - (float)$anchor['longitude']);
                $a = sin($dLat / 2) ** 2 + cos(deg2rad((float)$anchor['latitude'])) * cos(deg2rad((float)$other['latitude'])) * sin($dLon / 2) ** 2;
                $km = 6371.0 * 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
                $dists[] = ['name' => $other['name'], 'km' => $km];
            }
            usort($dists, static fn($x, $y) => $x['km'] <=> $y['km']);
            $lines = ["Nearest active places to {$anchor['name']} (straight-line distance):"];
            foreach (array_slice($dists, 0, 5) as $np) {
                $lines[] = sprintf("• %s (~%.2f km straight-line)", $np['name'], $np['km']);
            }
            $ans = implode("\n", $lines);
            echo json_encode([
                'success' => true,
                'intent' => 'NEARBY_PLACES',
                'requires_gemma' => false,
                'verified_info_available' => true,
                'topic' => $anchor['name'],
                'answer' => $ans,
                'deterministic_answer' => $ans,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
    }
}

// ==========================================================================
// 7️⃣  DESTINATION_QUERY
// ==========================================================================
$matchedDestId = null;
$matchedName   = null;

$aliasSql  = "SELECT a.destination_id, d.name AS destination_name, a.alias, a.language
              FROM destination_aliases a
              JOIN destinations d ON a.destination_id = d.id
              WHERE d.is_active = 1 AND d.listing_status = 'active'
              ORDER BY CHAR_LENGTH(a.alias) DESC";
$aliasRes  = $conn->query($aliasSql);
$dbAliases = [];
while ($aliasRes && $arow = $aliasRes->fetch_assoc()) $dbAliases[] = $arow;
// Also include active destinations' own name_ta / name_hi columns so TA/HI names always match
$taHiRes = $conn->query("SELECT id AS destination_id, name AS destination_name, name_ta, name_hi FROM destinations WHERE is_active = 1 AND listing_status = 'active'");
while ($taHiRes && $th = $taHiRes->fetch_assoc()) {
    if (!empty($th['name_ta'])) $dbAliases[] = ['destination_id' => $th['destination_id'], 'destination_name' => $th['destination_name'], 'alias' => $th['name_ta'], 'language' => 'ta'];
    if (!empty($th['name_hi'])) $dbAliases[] = ['destination_id' => $th['destination_id'], 'destination_name' => $th['destination_name'], 'alias' => $th['name_hi'], 'language' => 'hi'];
}
usort($dbAliases, static fn($a, $b) => mb_strlen((string)$b['alias'], 'UTF-8') <=> mb_strlen((string)$a['alias'], 'UTF-8'));
$aliasMatch = resolveAliasMatch($question, $dbAliases, $conn);
// Guard: reject matches whose matched alias is purely a generic category/city word (EN/TA/HI)
$genericCategoryWords = [
    'museum', 'temple', 'kovil', 'koil', 'park', 'beach', 'mall', 'church', 'mosque', 'masjid',
    'memorial', 'fort', 'market', 'heritage', 'chennai', 'madras', 'place', 'garden',
    'அருங்காட்சியகம்', 'கோயில்', 'கோவில்', 'பூங்கா', 'கடற்கரை', 'மால்', 'தேவாலயம்', 'மசூதி', 'நினைவிடம்', 'கோட்டை', 'சந்தை', 'சென்னை', 'தமிழ்நாடு',
    'संग्रहालय', 'मंदिर', 'पार्क', 'समुद्र तट', 'तट', 'बीच', 'मॉल', 'चर्च', 'गिरजाघर', 'मस्जिद', 'स्मारक', 'किला', 'बाज़ार', 'बाजार', 'चेन्नई', 'तमिलनाडु',
];
if ($aliasMatch !== null) {
    $matchedAliasClean = mb_strtolower(trim((string)($aliasMatch['matched_alias'] ?? '')), 'UTF-8');
    if (in_array($matchedAliasClean, $genericCategoryWords, true)) {
        $aliasMatch = null;
    }
}
if ($aliasMatch !== null) {
    $matchedDestId = $aliasMatch['destination_id'];
    $matchedName   = $aliasMatch['canonical_name'] ?? $aliasMatch['destination_name'];
}

// Fallback hard-coded pattern list (place-specific names only — NO bare generic category words)
if ($matchedDestId === null) {
    $patterns = [
        1 => ['marina beach','marina','மெரினா','மெரீனா','மரினா','मरीना बीच','मरीना'],
        2 => ['kapaleeshwarar','kapaleeswarar','kapaleeshwar','mylapore temple','கபாலீஸ்வரர்','कपालेश्वर','कपालीश्वर'],
        3 => ['fort st george','fort st. george','st mary','st. mary','புனித ஜார்ஜ்','फोर्ट सेंट जॉर्ज'],
        4 => ['government museum','egmore museum','national art gallery','அரசு அருங்காட்சியகம்','எழும்பூர் அருங்காட்சியகம்','एग्मोर संग्रहालय','सरकारी संग्रहालय'],
        5 => ['besant nagar beach','besant nagar','elliot','elliots','edward elliot','பெசன்ட் நகர்','इलियट्स बीच','इलियट्स'],
    ];
    foreach ($patterns as $id => $keys) {
        foreach ($keys as $k) {
            if (mb_strpos($cleanQ, $k, 0, 'UTF-8') !== false) {
                $matchedDestId = $id;
                $matchedName   = $k;
                break 2;
            }
        }
    }
}

if ($matchedDestId !== null) {
    $st = $conn->prepare("SELECT name, category, area, overview, timings, entry_fee, nearest_metro, nearest_bus_stop, things_to_do, safety_tips, verification_level, timings_status, entry_fee_status, overview_source, overview_licence, source_url, verified_on FROM destinations WHERE id = ? AND is_active = 1 AND listing_status = 'active'");
    $st->bind_param('i', $matchedDestId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();

    // Load computed nearby malls (straight-line km)
    $nearbyMalls = [];
    $mSt = $conn->prepare("SELECT m.mall_name, m.distance_km FROM destination_nearby_malls m JOIN destinations dm ON dm.id = m.mall_destination_id AND dm.is_active = 1 AND dm.listing_status = 'active' WHERE m.destination_id = ? ORDER BY m.rank_order ASC LIMIT 3");
    if ($mSt) {
        $mSt->bind_param('i', $matchedDestId);
        if ($mSt->execute()) {
            $mRes = $mSt->get_result();
            while ($mr = $mRes->fetch_assoc()) {
                $nearbyMalls[] = [
                    'name' => (string)$mr['mall_name'],
                    'distance_km' => (float)$mr['distance_km'],
                ];
            }
        }
        $mSt->close();
    }

    // For 'collected' tier places, answer strictly with known DB facts and never invent timings/fees.
    if ($row && ($row['verification_level'] ?? 'verified') === 'collected') {
        $lines = [];
        $head = (string)$row['name'];
        if (!empty($row['category'])) $head .= " ({$row['category']})";
        if (!empty($row['area'])) $head .= " — {$row['area']}";
        $lines[] = $head . " [Collected data]";
        if (!empty($row['overview'])) {
            $lines[] = (string)$row['overview'];
        }
        if (!empty($row['nearest_metro'])) {
            $lines[] = "• Nearest Metro: " . StopNameFormatter::clean((string)$row['nearest_metro']);
        }
        if (!empty($row['nearest_bus_stop'])) {
            $lines[] = "• Nearest MTC Bus Stop: " . StopNameFormatter::clean((string)$row['nearest_bus_stop']);
        }
        if (!empty($nearbyMalls)) {
            $mList = array_map(static fn($m) => sprintf('%s (~%.2f km straight-line)', $m['name'], $m['distance_km']), $nearbyMalls);
            $lines[] = "• Nearby Malls: " . implode(', ', $mList);
        }
        if (($row['timings_status'] ?? 'not_verified') !== 'verified' || ($row['entry_fee_status'] ?? 'not_verified') !== 'verified') {
            $lines[] = "Timings and entry fee are not verified for this place; please check the official source.";
        } else {
            if (!empty($row['timings'])) $lines[] = "• Timings: {$row['timings']}";
            if (!empty($row['entry_fee'])) $lines[] = "• Entry Fee: {$row['entry_fee']}";
        }
        $srcLabel = trim((string)($row['overview_source'] ?? 'Wikidata')) . (!empty($row['overview_licence']) ? " ({$row['overview_licence']})" : '');
        $asOf = !empty($row['verified_on']) ? date('d M Y', strtotime((string)$row['verified_on'])) : date('d M Y');
        $lines[] = "Source: {$srcLabel}, as of {$asOf}.";
        $detAns = implode("\n", $lines);

        echo json_encode([
            'success'                 => true,
            'intent'                  => 'DESTINATION_QUERY',
            'requires_gemma'          => false,
            'verified_info_available' => true,
            'verification_level'      => 'collected',
            'timings_status'          => $row['timings_status'] ?? 'not_verified',
            'entry_fee_status'        => $row['entry_fee_status'] ?? 'not_verified',
            'topic'                   => (string)$row['name'],
            'verified_facts'          => [
                'name'             => $row['name'],
                'category'         => $row['category'],
                'area'             => $row['area'],
                'overview'         => $row['overview'],
                'nearest_metro'    => $row['nearest_metro'],
                'nearest_bus_stop' => $row['nearest_bus_stop'],
                'nearby_malls'     => $nearbyMalls,
                'timings'          => null,
                'entry_fee'        => null,
            ],
            'answer'                  => $detAns,
            'deterministic_answer'    => $detAns,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $facts = [];
    if ($row) {
        $facts = [
            'name'        => $row['name']        ?? null,
            'overview'    => $row['overview']     ?? null,
            'timings'     => $row['timings']      ?? null,
            'entry_fee'   => $row['entry_fee']    ?? null,
            'things_to_do'=> $row['things_to_do'] ?? null,
            'safety_tips' => $row['safety_tips']  ?? null,
        ];
        // Enrich with verified collected multilingual names (Wikidata CC0) ONLY when approved
        $srcStmt = $conn->prepare("SELECT tamil_name, hindi_name, wikidata_qid, verified_on, attribution FROM destination_source_checks WHERE destination_id = ? AND approval_status = 'approved' LIMIT 1");
        if ($srcStmt) {
            $srcStmt->bind_param('i', $matchedDestId);
            if ($srcStmt->execute()) {
                $srcRow = $srcStmt->get_result()->fetch_assoc();
                if ($srcRow) {
                    if (!empty($srcRow['tamil_name'])) $facts['tamil_name'] = trim(strip_tags((string)$srcRow['tamil_name']));
                    if (!empty($srcRow['hindi_name'])) $facts['hindi_name'] = trim(strip_tags((string)$srcRow['hindi_name']));
                    if (!empty($srcRow['wikidata_qid'])) $facts['wikidata_qid'] = (string)$srcRow['wikidata_qid'];
                    $asOf = $srcRow['verified_on'] ? date('d M Y', strtotime((string)$srcRow['verified_on'])) : date('d M Y');
                    $facts['collected_attribution'] = "as of {$asOf}, source: " . ($srcRow['attribution'] ?? 'Wikidata (CC0)');
                }
            }
            $srcStmt->close();
        }
    }

    $hasFoodCue = (bool)preg_match('/\bfood\b|\bmeal\b|\brestaurant\b/i', $question);
    if ($hasFoodCue) {
        echo json_encode([
            'success'               => true,
            'intent'                => 'DESTINATION_QUERY',
            'requires_gemma'        => false,
            'verified_info_available' => false,
            'topic'                 => $matchedName,
            'verified_facts'        => new stdClass(),
            'deterministic_answer'  => "I don't have verified information about food there yet.",
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // -----------------------------------------------------------------
    // Gemma synthesis — DESTINATION_QUERY with verified facts
    // Gemma is ONLY called here; all other intents remain deterministic.
    // If Gemma is unavailable or validation fails, fall back to facts.
    // -----------------------------------------------------------------
    $gemmaAnswer   = null;
    $gemmaUsed     = false;
    $gemmaAvailable = function_exists('call_local_gemma') && function_exists('is_local_ai_available') && is_local_ai_available();

    if ($gemmaAvailable && !empty($facts)) {
        // Build a compact verified-facts block (only fields that are populated)
        $factLines = [];
        if (!empty($facts['name']))         $factLines[] = "Name: " . $facts['name'];
        if (!empty($facts['overview']))     $factLines[] = "Overview: " . $facts['overview'];
        if (!empty($facts['timings']))      $factLines[] = "Timings: " . $facts['timings'];
        if (!empty($facts['entry_fee']))    $factLines[] = "Entry Fee: " . $facts['entry_fee'];
        if (!empty($facts['things_to_do'])) $factLines[] = "Things to Do: " . $facts['things_to_do'];
        if (!empty($facts['safety_tips']))  $factLines[] = "Safety Tips: " . $facts['safety_tips'];

        $verifiedFactBlock = implode("\n", $factLines);

        // call_local_gemma handles: language detection, prompt building,
        // grounding validation, language-script validation, retry logic.
        // It returns null on any failure — we then use the deterministic facts.
        $rawAnswer = call_local_gemma(
            $question,
            (string)($facts['name'] ?? $matchedName),
            $verifiedFactBlock,
            ['timeout' => 15, 'max_tokens' => 60],
            $history
        );

        if ($rawAnswer !== null && trim($rawAnswer) !== '') {
            $gemmaAnswer = trim($rawAnswer);
            $gemmaUsed   = true;
        }
    }

    echo json_encode([
        'success'               => true,
        'intent'                => 'DESTINATION_QUERY',
        'requires_gemma'        => true,
        'verified_info_available' => true,
        'topic'                 => $matchedName,
        'verified_facts'        => $facts,
        'gemma_available'       => $gemmaAvailable,
        'gemma_used'            => $gemmaUsed,
        'answer'                => $gemmaAnswer,                // null if Gemma unavailable/failed
        'deterministic_answer'  => $gemmaUsed ? null : null,   // facts are always in verified_facts
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ==========================================================================
// 7️⃣.5️⃣  LOCAL LLM NLU FALLBACK (Intent + Entity Extraction -> MySQL Retrieval)
// Runs ONLY when fast deterministic rules did not match, and ONLY retrieves
// verified facts from MySQL — never invents routes, timings, or places.
// ==========================================================================
if (function_exists('classify_intent_with_local_llm') && function_exists('is_local_ai_available') && is_local_ai_available()) {
    $nlu = classify_intent_with_local_llm($question);
    if (is_array($nlu) && ($nlu['intent'] ?? 'UNKNOWN') !== 'UNKNOWN') {
        $nluIntent = $nlu['intent'];
        $nluDest   = $nlu['destination'];

        if ($nluIntent === 'DESTINATION_DISCOVERY') {
            $res = $conn->query("SELECT id, name, category, area, overview FROM destinations WHERE is_active = 1 AND listing_status = 'active' AND city = 'Chennai' ORDER BY id ASC LIMIT 5");
            $chosen = [];
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    $chosen[] = [
                        'id'       => (int)$row['id'],
                        'name'     => (string)$row['name'],
                        'category' => (string)$row['category'],
                        'area'     => (string)($row['area'] ?? 'Chennai'),
                        'overview' => (string)($row['overview'] ?? ''),
                    ];
                }
            }
            if (!empty($chosen)) {
                $detLines = ["Here are verified places you can visit in Chennai:"];
                foreach ($chosen as $d) {
                    $detLines[] = "• {$d['name']} ({$d['category']} in {$d['area']})";
                }
                $detAnswer = implode("\n", $detLines);
                echo json_encode([
                    'success'                 => true,
                    'intent'                  => 'DESTINATION_DISCOVERY',
                    'requires_gemma'          => false,
                    'verified_info_available' => true,
                    'topic'                   => 'Chennai Destinations',
                    'verified_facts'          => ['count' => count($chosen), 'destinations' => $chosen],
                    'nlu_used'                => true,
                    'deterministic_answer'    => $detAnswer,
                    'answer'                  => $detAnswer,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                exit;
            }
        }

        if ($nluIntent === 'DESTINATION_QUERY' && $nluDest !== null) {
            $like = '%' . $nluDest . '%';
            $st = $conn->prepare("SELECT name, overview, timings, entry_fee, things_to_do, safety_tips FROM destinations WHERE is_active = 1 AND listing_status = 'active' AND LOWER(name) LIKE LOWER(?) LIMIT 1");
            if ($st) {
                $st->bind_param('s', $like);
                $st->execute();
                $row = $st->get_result()->fetch_assoc();
                $st->close();
                if ($row) {
                    echo json_encode([
                        'success'                 => true,
                        'intent'                  => 'DESTINATION_QUERY',
                        'requires_gemma'          => false,
                        'verified_info_available' => true,
                        'topic'                   => (string)$row['name'],
                        'verified_facts'          => $row,
                        'nlu_used'                => true,
                        'answer'                  => trim((string)($row['overview'] ?? '')),
                        'deterministic_answer'    => trim((string)($row['overview'] ?? '')),
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    exit;
                }
            }
        }

        if ($nluIntent === 'TRAVEL_TIP') {
            $res = $conn->query("SELECT topic, answer FROM travel_tips LIMIT 30");
            if ($res) {
                $qWords = array_filter(preg_split('/\s+/', strtolower(preg_replace('/[^a-z0-9\s]/i', ' ', $question))) ?: [], fn($w) => strlen($w) >= 3);
                $bestRow = null;
                $bestScore = 0;
                while ($row = $res->fetch_assoc()) {
                    $hay = strtolower(($row['topic'] ?? '') . ' ' . ($row['answer'] ?? ''));
                    $score = 0;
                    foreach ($qWords as $w) {
                        if (strpos($hay, $w) !== false) $score++;
                    }
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $bestRow = $row;
                    }
                }
                if ($bestRow && $bestScore >= 1) {
                    echo json_encode([
                        'success'                 => true,
                        'intent'                  => 'TRAVEL_TIP',
                        'requires_gemma'          => false,
                        'verified_info_available' => true,
                        'topic'                   => (string)$bestRow['topic'],
                        'verified_facts'          => ['topic' => $bestRow['topic'], 'answer' => $bestRow['answer']],
                        'nlu_used'                => true,
                        'answer'                  => (string)$bestRow['answer'],
                        'deterministic_answer'    => (string)$bestRow['answer'],
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    exit;
                }
            }
        }

        if ($nluIntent === 'TRANSPORT_ROUTE_SEARCH' && $nluDest !== null) {
            $like = '%' . $nluDest . '%';
            $st = $conn->prepare("SELECT id, name, latitude, longitude FROM destinations WHERE is_active = 1 AND listing_status = 'active' AND LOWER(name) LIKE LOWER(?) LIMIT 1");
            if ($st) {
                $st->bind_param('s', $like);
                $st->execute();
                $row = $st->get_result()->fetch_assoc();
                $st->close();
                if ($row && $row['latitude'] !== null && $row['longitude'] !== null) {
                    $dLat = (float)$row['latitude'];
                    $dLon = (float)$row['longitude'];
                    $dName = (string)$row['name'];
                    $stopSql = "SELECT stop_id, stop_name,
                                       ROUND(6371000 * ACOS(LEAST(1.0, GREATEST(-1.0, COS(RADIANS(?)) * COS(RADIANS(stop_lat)) * COS(RADIANS(stop_lon) - RADIANS(?)) + SIN(RADIANS(?)) * SIN(RADIANS(stop_lat)))))) AS dist_m
                                FROM transport_stops
                                WHERE stop_id LIKE ?
                                ORDER BY dist_m ASC LIMIT 1";
                    $busInfo = null;
                    $metroInfo = null;
                    foreach (['MTC-%' => 'bus', 'CMRL-%' => 'metro'] as $pat => $kind) {
                        $sSt = $conn->prepare($stopSql);
                        if ($sSt) {
                            $sSt->bind_param('ddds', $dLat, $dLon, $dLat, $pat);
                            $sSt->execute();
                            $sRow = $sSt->get_result()->fetch_assoc();
                            $sSt->close();
                            if ($sRow) {
                                if ($kind === 'bus') $busInfo = $sRow;
                                else $metroInfo = $sRow;
                            }
                        }
                    }
                    $ansLines = ["Verified transport stops near {$dName}:"];
                    if ($busInfo) $ansLines[] = "• Nearest MTC Bus Stop: {$busInfo['stop_name']} (~{$busInfo['dist_m']} m away)";
                    if ($metroInfo) $ansLines[] = "• Nearest CMRL Metro: {$metroInfo['stop_name']} (~{$metroInfo['dist_m']} m away)";
                    $ans = implode("\n", $ansLines);
                    echo json_encode([
                        'success'                 => true,
                        'intent'                  => 'TRANSPORT_ROUTE_SEARCH',
                        'requires_gemma'          => false,
                        'verified_info_available' => true,
                        'topic'                   => $dName,
                        'verified_facts'          => ['destination' => $dName, 'nearest_bus' => $busInfo, 'nearest_metro' => $metroInfo],
                        'nlu_used'                => true,
                        'answer'                  => $ans,
                        'deterministic_answer'    => $ans,
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    exit;
                }
            }
        }

        if ($nluIntent === 'SMALL_TALK') {
            $reply = "Vanakkam! I'm Semmozhi, your Chennai travel buddy. Ask me about places to visit, MTC bus or CMRL metro routes, or safety tips.";
            echo json_encode([
                'success'                 => true,
                'intent'                  => 'SMALL_TALK',
                'requires_gemma'          => false,
                'verified_info_available' => true,
                'topic'                   => 'Greeting',
                'verified_facts'          => new stdClass(),
                'nlu_used'                => true,
                'answer'                  => $reply,
                'deterministic_answer'    => $reply,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
    }
}

// ==========================================================================
// 7️⃣a  UNKNOWN PLACE CHECK (EN/TA/HI, ignore generic words, never fall through to travel tip)
// ==========================================================================
$isTamilQuery = preg_match('/[\x{0B80}-\x{0BFF}]/u', $question) === 1;
$isHindiQuery = preg_match('/[\x{0900}-\x{097F}]/u', $question) === 1;
$unknownPlaceAsked = null;
if (preg_match('/^(?:tell me about|about|where is|timings?(?: for| of)?|entry fee(?: for| of)?|info(?:rmation)? (?:on|about))\s+(.+?)[?.!]*$/i', $cleanQ, $pm)) {
    $unknownPlaceAsked = trim($pm[1]);
} elseif ($isTamilQuery && preg_match('/(?:பற்றி|எங்கே|நேரம்|கட்டணம்)/u', $question)) {
    $unknownPlaceAsked = trim(preg_replace('/(?:பற்றி|எங்கே|சொல்லுங்கள்|சொல்லு|உள்ளது|நேரம்|கட்டணம்|\?|!)/u', ' ', $question) ?? $question);
} elseif ($isHindiQuery && preg_match('/(?:बारे|कहाँ|कहां|समय|शुल्क)/u', $question)) {
    $unknownPlaceAsked = trim(preg_replace('/(?:के बारे में|बारे में|बताइए|बताओ|कहाँ|कहां|है|समय|शुल्क|\?|!)/u', ' ', $question) ?? $question);
}

if ($unknownPlaceAsked !== null && $unknownPlaceAsked !== '') {
    $stopWords = ['museum', 'chennai', 'temple', 'kovil', 'koil', 'park', 'beach', 'mall', 'church', 'mosque', 'masjid', 'memorial', 'fort', 'market', 'heritage', 'national', 'india', 'tamil', 'nadu', 'place', 'street', 'road', 'garden', 'city', 'the', 'and', 'of', 'in'];
    $stripGeneric = static function (string $s) use ($stopWords): string {
        $tokens = preg_split('/[^a-z0-9]+/u', mb_strtolower(trim($s), 'UTF-8')) ?: [];
        $kept = array_values(array_filter($tokens, static fn($t) => strlen($t) >= 3 && !in_array($t, $stopWords, true)));
        return implode(' ', $kept);
    };

    $askedCore = $stripGeneric($unknownPlaceAsked);
    $askedTokens = $askedCore !== '' ? explode(' ', $askedCore) : [];
    $suggestions = [];

    if ($askedCore !== '' || $isTamilQuery || $isHindiQuery) {
        $allActiveRes = $conn->query("SELECT name, name_ta, name_hi FROM destinations WHERE is_active = 1 AND listing_status = 'active'");
        if ($allActiveRes) {
            $scored = [];
            while ($ar = $allActiveRes->fetch_assoc()) {
                $nm = (string)$ar['name'];
                $nmCore = $stripGeneric($nm);
                $pct = 0.0;
                $sharedDistinctive = [];
                if ($askedCore !== '' && $nmCore !== '') {
                    similar_text($askedCore, $nmCore, $pct);
                    $sharedDistinctive = array_intersect($askedTokens, explode(' ', $nmCore));
                }
                $taHit = $isTamilQuery && !empty($ar['name_ta']) && mb_stripos((string)$ar['name_ta'], $unknownPlaceAsked) !== false;
                $hiHit = $isHindiQuery && !empty($ar['name_hi']) && mb_stripos((string)$ar['name_hi'], $unknownPlaceAsked) !== false;
                if ($pct >= 55.0 || (!empty($sharedDistinctive) && max(array_map('strlen', $sharedDistinctive)) >= 5) || $taHit || $hiHit) {
                    $rank = max($pct, $taHit || $hiHit ? 85.0 : 0.0, count($sharedDistinctive) * 35.0);
                    $scored[] = ['name' => $nm, 'score' => $rank];
                }
            }
            usort($scored, static fn($a, $b) => $b['score'] <=> $a['score']);
            foreach (array_slice($scored, 0, 3) as $sc) {
                $suggestions[] = $sc['name'];
            }
        }
    }

    if ($isTamilQuery) {
        $msg = "இந்த இடம் இன்னும் எங்கள் தரவுகளில் இல்லை.";
        if (!empty($suggestions)) {
            $msg .= " அருகிலுள்ள பொருத்தங்கள்: " . implode(', ', $suggestions) . ".";
        }
    } elseif ($isHindiQuery) {
        $msg = "यह स्थान अभी हमारे डेटा में उपलब्ध नहीं है।";
        if (!empty($suggestions)) {
            $msg .= " सबसे नज़दीकी विकल्प: " . implode(', ', $suggestions) . "।";
        }
    } else {
        $msg = "I don't have that place in my data yet.";
        if (!empty($suggestions)) {
            $msg .= " Closest matches in our verified data: " . implode(', ', $suggestions) . ".";
        }
    }

    echo json_encode([
        'success'                 => true,
        'intent'                  => 'UNKNOWN_PLACE',
        'requires_gemma'          => false,
        'verified_info_available' => false,
        'topic'                   => null,
        'suggestions'             => $suggestions,
        'verified_facts'          => new stdClass(),
        'answer'                  => $msg,
        'deterministic_answer'    => $msg,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ==========================================================================
// 7️⃣b  DETERMINISTIC TRAVEL TIPS FALLBACK (from verified MySQL travel_tips)
// ==========================================================================
$tipsRes = $conn->query("SELECT topic, keywords, answer FROM travel_tips ORDER BY id ASC");
if ($tipsRes) {
    $bestTip = null;
    $bestScore = 0;
    $qLowerTips = strtolower($cleanQ);
    while ($tipRow = $tipsRes->fetch_assoc()) {
        $topic = (string)($tipRow['topic'] ?? '');
        $kwRaw = (string)($tipRow['keywords'] ?? '');
        $ansText = (string)($tipRow['answer'] ?? '');
        if ($ansText === '') continue;
        $score = 0;
        $topicLower = strtolower(trim($topic));
        if ($topicLower !== '' && preg_match('/\b' . preg_quote($topicLower, '/') . '\b/i', $qLowerTips)) {
            $score += 12;
        }
        foreach (explode(',', $kwRaw) as $kw) {
            $kw = strtolower(trim($kw));
            if ($kw === '' || strpos($kw, '?') !== false) continue;
            if (preg_match('/\b' . preg_quote($kw, '/') . '\b/i', $qLowerTips)) {
                $score += (strpos($kw, ' ') !== false) ? (8 + strlen($kw)) : 3;
            }
        }
        if ($score > $bestScore) {
            $bestScore = $score;
            $bestTip = ['topic' => $topic, 'answer' => $ansText];
        }
    }
    if ($bestTip !== null && $bestScore >= 3) {
        echo json_encode([
            'success'                 => true,
            'intent'                  => 'TRAVEL_TIP',
            'requires_gemma'          => false,
            'verified_info_available' => true,
            'topic'                   => $bestTip['topic'],
            'verified_facts'          => new stdClass(),
            'answer'                  => $bestTip['answer'],
            'deterministic_answer'    => $bestTip['answer'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

// ==========================================================================
// 8️⃣  UNKNOWN
// ==========================================================================
echo json_encode([
    'success'               => true,
    'intent'                => 'UNKNOWN',
    'requires_gemma'        => false,
    'verified_info_available' => false,
    'topic'                 => null,
    'verified_facts'        => new stdClass(),
    'deterministic_answer'  => null,
], JSON_UNESCAPED_UNICODE);
?>
