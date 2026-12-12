package com.example.tourcompanion

import android.content.Context
import android.util.Log
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import java.util.Locale

/**
 * One place that decides how a question is answered using intent-driven routing:
 *   1. Emergency (highest priority, deterministic 112 guidance, zero AI call)
 *   2. Explicit transport intent (static Chennai GTFS + dynamic MTC scheduled timing)
 *   3. Small talk (instant local response, no network overhead)
 *   4. Location-dependent intents (NEARBY_ATTRACTIONS, DISTANCE_DIRECTIONS, LOST_DISORIENTED - Phase 5 flags only)
 *   5. Destination & knowledge queries via backend query.php (MySQL verified facts + local Gemma synthesis)
 *   6. Local SQLite / KnowledgeBase fallback when backend is unavailable
 *   7. Graceful offline behavior
 */
class AnswerRepository(
    context: Context,
    private val transport: TransportRepository = AppServices.transportRepository(context.applicationContext),
    private val remote: AiAnswerClient = AiAnswerClient(AppConfig.QUERY_URL),
    private val local: QueryProcessor = AppServices.queryProcessor(context.applicationContext),
    private val location: AppLocationManager = AppServices.locationProvider(context.applicationContext)
) {

    enum class Source { BACKEND, LOCAL, SMALL_TALK, NONE, TRANSPORT }

    data class Answer(
        val text: String,
        val source: Source,
        val pendingDestination: String? = null,
        val needsOriginPrompt: Boolean = false
    )

    data class RouteContext(
        val origin: String?,
        val destination: String,
        val busCount: Int,
        val hasMetro: Boolean,
        val estimatedMinutes: Int?,
        val estimatedFare: String?
    )

    companion object {
        @Volatile
        var lastRouteContext: RouteContext? = null
            private set

        fun clearRouteContext() {
            lastRouteContext = null
        }

        const val DESTINATION_OFFLINE_MESSAGE = "Destination details require a connection to the travel database."
        const val EMERGENCY_RESPONSE = "If you are facing an emergency in India, call 112 or seek help from nearby authorities or trusted people."
        const val NEARBY_ATTRACTIONS_UNAVAILABLE = "To find attractions near you, Semmozhi needs your location. Please grant location access to see nearby places."
        const val DISTANCE_DIRECTIONS_UNAVAILABLE = "Distance and direction calculations from your current location are not yet available."
        const val DISTANCE_LOCATION_REQUIRED_MESSAGE = "To calculate the distance to a destination, Semmozhi needs your location. Please grant location access."
        const val DISTANCE_OFFLINE_MESSAGE = "Distance information requires a connection to the travel database."
        const val LOST_DISORIENTED_MESSAGE = "If you are lost or disoriented, please stay in a safe, well-lit area or call 112 for emergency help. Location-based navigation is not yet available."

        const val LOCATION_DISABLED_MESSAGE = "Device location is turned off. Please enable location services on your device to continue."
        const val LOCATION_FIX_UNAVAILABLE_MESSAGE = "Semmozhi is unable to get your current location right now. Please ensure you have a clear GPS signal and try again."

        fun namedOriginRoutingLimitationMessage(targetName: String, originName: String): String =
            "I can identify $targetName, but Semmozhi can't calculate a route from $originName yet. Your phone's current location is used only for distance estimates."
    }

    private val appContext = context.applicationContext

    suspend fun answer(
        question: String,
        userLat: Double? = null,
        userLon: Double? = null,
        conversationHistory: List<ConversationMessage> = emptyList()
    ): Answer {
        val trimmed = question.trim()
        if (trimmed.isEmpty()) {
            return Answer(getStringSafe(R.string.type_question_first, "Please type a question first."), Source.NONE)
        }

        // Contextual Destination Memory / Session Anaphora Resolution:
        val hasAnaphora = local.hasAnaphoraReference(trimmed)
        val beforeMemory = QueryProcessor.lastResolvedDestination?.canonicalName
        val effectiveQuestion = local.resolveAnaphora(trimmed)

        // Deterministic Intent Classification
        val classification = local.classifyTravelIntent(effectiveQuestion)
        val resolvedDest = local.resolveDestination(effectiveQuestion)
        val afterMemory = QueryProcessor.lastResolvedDestination?.canonicalName
        val usedRemembered = hasAnaphora && beforeMemory != null && resolvedDest?.canonicalName == beforeMemory

        Log.i("DestinationMemoryTrace", "Query: '$trimmed' | Effective: '$effectiveQuestion' | Intent: ${classification.intent} | ResolvedDest: ${resolvedDest?.canonicalName} | UsedRemembered: $usedRemembered | Memory: $afterMemory")

        // 1. EMERGENCY (highest priority — pre-empts all handlers, zero AI call, works 100% offline)
        if (classification.intent == TravelIntent.EMERGENCY) {
            val emergencyText = try {
                withContext(Dispatchers.Default) {
                    local.processQuery("emergency")?.answer
                } ?: EMERGENCY_RESPONSE
            } catch (_: Exception) {
                EMERGENCY_RESPONSE
            }
            return Answer(emergencyText, Source.LOCAL)
        }

        // 1b. OUT-OF-SCOPE DESTINATIONS (Fix D: deterministic Chennai-scope notice)
        detectOutOfScopeDestination(effectiveQuestion)?.let { place ->
            return Answer(
                "Verified travel information for $place is not available right now. Semmozhi currently provides verified Chennai travel, transport, and attraction information.",
                Source.LOCAL
            )
        }

        // 1c. VAGUE NON-TRANSPORT CLARIFICATIONS (Fix G)
        val vagueLower = trimmed.lowercase(Locale.ROOT).trimEnd('?', '.', '!', ' ')
        if (vagueLower == "where should i go" || vagueLower == "where can i go") {
            return Answer(
                "I'd love to help! What kind of place are you looking for — a beach, temple, shopping mall, or museum?",
                Source.LOCAL
            )
        }
        if ((vagueLower == "what can i do" || vagueLower == "what to do" || vagueLower == "things to do") &&
            resolvedDest == null && beforeMemory == null
        ) {
            return Answer(
                "Which place in Chennai are you asking about?",
                Source.LOCAL
            )
        }
        if (hasAnaphora && beforeMemory == null && classification.intent == TravelIntent.DISTANCE_DIRECTIONS) {
            return Answer(
                "Which place in Chennai would you like the distance to?",
                Source.LOCAL
            )
        }

        // 1d. FOLLOW-UP ROUTE QUESTIONS (Fare, Duration, Return Trip)
        val lowerQ = trimmed.lowercase(Locale.ROOT)
        val routeCtx = lastRouteContext
        if (routeCtx != null) {
            val isFareFollowUp = Regex("\\b(?:how much|cost|fare|ticket|price|charges?)\\b", RegexOption.IGNORE_CASE).containsMatchIn(lowerQ)
            val isTimeFollowUp = Regex("\\b(?:how long|duration|how much time|take to reach|travel time)\\b", RegexOption.IGNORE_CASE).containsMatchIn(lowerQ)
            val isReturnFollowUp = Regex("\\b(?:return trip|return route|come back|way back|return)\\b", RegexOption.IGNORE_CASE).containsMatchIn(lowerQ)

            if (isFareFollowUp) {
                val fareText = buildFareFollowUp(routeCtx)
                return Answer(fareText, Source.LOCAL)
            }
            if (isTimeFollowUp) {
                val timeText = buildTimeFollowUp(routeCtx)
                return Answer(timeText, Source.LOCAL)
            }
            if (isReturnFollowUp) {
                val orig = routeCtx.origin
                val dest = routeCtx.destination
                if (!orig.isNullOrBlank()) {
                    val offlineRet = OfflineTransitGraph.findRoute(dest, orig)
                    if (offlineRet != null) {
                        lastRouteContext = RouteContext(
                            origin = dest,
                            destination = orig,
                            busCount = offlineRet.legs.count { it.mode == "Bus" },
                            hasMetro = offlineRet.legs.any { it.mode == "Metro" },
                            estimatedMinutes = offlineRet.estimatedMinutes,
                            estimatedFare = offlineRet.estimatedFareRange
                        )
                        return Answer(OfflineTransitGraph.formatOfflineRouteAnswer(offlineRet), Source.TRANSPORT)
                    }
                    val retIntent = TransportIntent(
                        subIntent = TransportSubIntent.TRANSPORT_ROUTE_SEARCH,
                        origin = dest,
                        destination = orig
                    )
                    val retAns = local.processTransportQuery(retIntent, transport, userLat, userLon)
                    return Answer(retAns, Source.TRANSPORT)
                }
                return Answer(
                    "Tell me where you want to return to from ${routeCtx.destination} (for example: Chennai Central, Egmore, or T. Nagar).",
                    Source.TRANSPORT,
                    pendingDestination = routeCtx.destination,
                    needsOriginPrompt = true
                )
            }
        }

        // 1e. DELAYED / MISSED BUS ALTERNATIVE ROUTE
        val isBusDelayed = Regex(
            "\\b(?:(?:bus|it)\\s+(?:has\\s+)?not\\s+cam[e]|didn'?t\\s+come|not\\s+coming|no\\s+bus|waited\\s+\\d+|missed\\s+(?:the\\s+)?bus)\\b",
            RegexOption.IGNORE_CASE
        ).containsMatchIn(lowerQ)
        if (isBusDelayed && (routeCtx != null || beforeMemory != null || lowerQ.contains("saveetha") || lowerQ.contains("poonamalle"))) {
            val targetDest: String? = routeCtx?.destination ?: resolvedDest?.canonicalName
            val header = "If your bus hasn't arrived after waiting, you can board any frequent bus crossing your stop or a white auto (share-auto) to Poonamallee Bus Stand (POONAMALLEE BUS STAND METRO), where both frequent MTC buses and the CMRL Yellow Line Metro operate."
            if (!targetDest.isNullOrBlank()) {
                val altIntent = TransportIntent(
                    subIntent = TransportSubIntent.TRANSPORT_ROUTE_SEARCH,
                    origin = "POONAMALLEE BUS STAND METRO",
                    destination = targetDest,
                    mode = "metro"
                )
                val altAns = local.processTransportQuery(altIntent, transport, userLat, userLon)
                if (altAns.isNotBlank() && !altAns.contains("couldn't find", ignoreCase = true)) {
                    return Answer("$header\n\nFastest Metro alternative to $targetDest:\n$altAns", Source.TRANSPORT)
                }
            }
            return Answer(
                "$header\n\nFrom POONAMALLEE BUS STAND METRO, you can take the CMRL Yellow Line to Vadapalani and transfer to the Green Line for CMBT, Thirumangalam (VR Chennai), Ashok Nagar, or Central.",
                Source.TRANSPORT
            )
        }

        // 2. TRANSPORT INTENTS (Deterministic transit GTFS / dynamic MTC scheduled timing)
        if (classification.intent == TravelIntent.TRANSPORT_NEARBY ||
            classification.intent == TravelIntent.TRANSPORT_ROUTE_SEARCH ||
            classification.intent == TravelIntent.TRANSPORT_ROUTE_TIMING
        ) {
            val transportIntent = classification.transportIntent ?: local.detectTransportIntent(trimmed)
            var lat = userLat
            var lon = userLon

            if (transportIntent.subIntent == TransportSubIntent.TRANSPORT_ROUTE_SEARCH &&
                transportIntent.origin == null && !transportIntent.destination.isNullOrBlank()
            ) {
                if ((lat == null || lon == null) && location.hasLocationPermission() && location.isLocationEnabled()) {
                    val fresh = location.getFreshCoordinates(timeoutMs = 4000L) ?: location.getLastKnownCoordinates()
                    if (fresh != null && AppLocationManager.isValidCoordinate(fresh.first, fresh.second)) {
                        lat = fresh.first
                        lon = fresh.second
                    }
                }
                if (lat == null || lon == null || !AppLocationManager.isValidCoordinate(lat, lon)) {
                    val cleanDest = NameFormatter.clean(transportIntent.destination)
                    return Answer(
                        text = "Tell me your starting location (origin) or turn on GPS to get routes to $cleanDest. You can also pick a hub below.",
                        source = Source.TRANSPORT,
                        pendingDestination = cleanDest,
                        needsOriginPrompt = true
                    )
                }
            }

            val tStart = System.currentTimeMillis()
            var transportAnswer = local.processTransportQuery(
                intent = transportIntent,
                repository = transport,
                userLat = lat,
                userLon = lon
            )
            val gtfsMs = System.currentTimeMillis() - tStart

            // Offline / fast corridor fallback if backend DB unreachable or no match
            if (transportIntent.subIntent == TransportSubIntent.TRANSPORT_ROUTE_SEARCH &&
                (transportAnswer.contains("can't access", ignoreCase = true) ||
                 transportAnswer.contains("unavailable", ignoreCase = true) ||
                 transportAnswer.contains("no routes matching", ignoreCase = true))
            ) {
                val offlineRoute = OfflineTransitGraph.findRoute(transportIntent.origin, transportIntent.destination)
                if (offlineRoute != null) {
                    transportAnswer = OfflineTransitGraph.formatOfflineRouteAnswer(offlineRoute)
                }
            }

            Log.d("SemmozhiTiming", "Stage=GTFS_SEARCH | Elapsed=${gtfsMs}ms | Origin=${transportIntent.origin} | Dest=${transportIntent.destination}")

            if (transportIntent.subIntent == TransportSubIntent.TRANSPORT_ROUTE_SEARCH &&
                !transportIntent.destination.isNullOrBlank() &&
                !transportAnswer.contains("no routes matching", ignoreCase = true) &&
                !transportAnswer.contains("can't access", ignoreCase = true)
            ) {
                val busMatches = Regex("\\bBus\\s+[A-Za-z0-9]+", RegexOption.IGNORE_CASE).findAll(transportAnswer).count()
                val hasMetro = transportAnswer.contains("Metro", ignoreCase = true)
                val estTime = Regex("~(\\d+)\\s*mins").find(transportAnswer)?.groupValues?.getOrNull(1)?.toIntOrNull()
                val estFare = Regex("(₹[0-9–-]+\\s*\\(approx\\.\\))").find(transportAnswer)?.groupValues?.getOrNull(1)
                lastRouteContext = RouteContext(
                    origin = transportIntent.origin?.let { NameFormatter.clean(it) },
                    destination = NameFormatter.clean(transportIntent.destination),
                    busCount = busMatches.coerceAtLeast(if (hasMetro) 0 else 1),
                    hasMetro = hasMetro,
                    estimatedMinutes = estTime,
                    estimatedFare = estFare
                )
            }
            return Answer(transportAnswer, Source.TRANSPORT)
        }

        // 3. SMALL TALK (Friendly conversation handled locally without network overhead)
        if (classification.intent == TravelIntent.SMALL_TALK) {
            val reply = SmallTalk.reply(trimmed)
                ?: "Hello! I'm Semmozhi, your travel companion. How can I help you today?"
            return Answer(reply, Source.SMALL_TALK)
        }

        // 4. LOCATION-DEPENDENT INTENTS
        when (classification.intent) {
            TravelIntent.NEARBY_ATTRACTIONS -> {
                val categoryFilter = extractNearbyCategory(trimmed)
                val namedLandmark = resolvedDest ?: QueryProcessor.aliasMatcher?.resolveDestination(effectiveQuestion)

                if (namedLandmark != null) {
                    // Fix F: Named landmark nearby MUST NOT use phone GPS
                    val landmarkResult = remote.askNearby(
                        question = trimmed,
                        destination = namedLandmark.canonicalName,
                        category = categoryFilter
                    )
                    if (landmarkResult != null && landmarkResult.answer.isNotBlank()) {
                        return Answer(landmarkResult.answer, Source.BACKEND)
                    }
                    return Answer(
                        "Unable to connect to the nearby attractions service right now. Please check your network connection.",
                        Source.LOCAL
                    )
                }

                var lat = userLat
                var lon = userLon
                if ((lat == null || lon == null) && location.hasLocationPermission() && location.isLocationEnabled()) {
                    val fresh = location.getFreshCoordinates() ?: location.getLastKnownCoordinates()
                    if (fresh != null) {
                        lat = fresh.first
                        lon = fresh.second
                    }
                }
                if (lat == null || lon == null) {
                    val message = when {
                        !location.hasLocationPermission() -> NEARBY_ATTRACTIONS_UNAVAILABLE
                        location.isLocationManagerAvailable() && !location.isLocationEnabled() -> LOCATION_DISABLED_MESSAGE
                        location.isLocationManagerAvailable() -> LOCATION_FIX_UNAVAILABLE_MESSAGE
                        else -> NEARBY_ATTRACTIONS_UNAVAILABLE
                    }
                    return Answer(message, Source.LOCAL)
                }
                // Phase 6A / Step 11A: GPS proximity -> destinations-nearby.php (with optional category)
                val nearbyResult = remote.askNearby(
                    question = trimmed,
                    userLat = lat,
                    userLon = lon,
                    category = categoryFilter
                )
                if (nearbyResult != null && nearbyResult.answer.isNotBlank()) {
                    return Answer(nearbyResult.answer, Source.BACKEND)
                }
                return Answer(
                    "Unable to connect to the nearby attractions service right now. Please check your network connection.",
                    Source.LOCAL
                )
            }
            TravelIntent.DISTANCE_DIRECTIONS -> {
                // Priority 5A: Transparent limitation for named-origin -> named-destination routing
                val compoundResult = local.resolveCompoundDestinations(effectiveQuestion)
                    ?: QueryProcessor.aliasMatcher?.resolveCompoundDestinations(effectiveQuestion)

                if (compoundResult != null && compoundResult.origin != null) {
                    val originName = compoundResult.origin.canonicalName
                    val targetName = compoundResult.target.canonicalName
                    return Answer(
                        namedOriginRoutingLimitationMessage(targetName, originName),
                        Source.LOCAL
                    )
                }

                // Resolve target destination before requesting GPS or hitting network
                val resolvedTarget = compoundResult?.target
                    ?: local.resolveDestination(effectiveQuestion)
                    ?: QueryProcessor.aliasMatcher?.resolveDestination(effectiveQuestion)

                if (resolvedTarget == null) {
                    val candidate = QueryProcessor.extractCandidateTarget(effectiveQuestion)
                    val targetDisplay = if (!candidate.isNullOrBlank()) candidate else effectiveQuestion
                    return Answer(
                        "I could not find a verified Chennai destination matching '$targetDisplay'.",
                        Source.LOCAL
                    )
                }

                var lat = userLat
                var lon = userLon
                if ((lat == null || lon == null) && location.hasLocationPermission() && location.isLocationEnabled()) {
                    val fresh = location.getFreshCoordinates() ?: location.getLastKnownCoordinates()
                    if (fresh != null) {
                        lat = fresh.first
                        lon = fresh.second
                    }
                }
                if (lat == null || lon == null) {
                    val message = when {
                        !location.hasLocationPermission() -> DISTANCE_LOCATION_REQUIRED_MESSAGE
                        location.isLocationManagerAvailable() && !location.isLocationEnabled() -> LOCATION_DISABLED_MESSAGE
                        location.isLocationManagerAvailable() -> LOCATION_FIX_UNAVAILABLE_MESSAGE
                        else -> DISTANCE_LOCATION_REQUIRED_MESSAGE
                    }
                    return Answer(message, Source.LOCAL)
                }
                // Phase 6B: Distance from current location -> destinations-distance.php
                val targetQuery = resolvedTarget.canonicalName
                val distanceResult = remote.askDistance(targetQuery, lat, lon)
                if (distanceResult != null && distanceResult.answer.isNotBlank()) {
                    return Answer(distanceResult.answer, Source.BACKEND)
                }
                return Answer(DISTANCE_OFFLINE_MESSAGE, Source.LOCAL)
            }
            TravelIntent.LOST_DISORIENTED -> {
                return Answer(LOST_DISORIENTED_MESSAGE, Source.LOCAL)
            }
            else -> { /* Proceed to backend / knowledge query routing */ }
        }

        // Priority 5A double safety: prevent named-origin routing from leaking to general knowledge
        val compoundCheck = local.resolveCompoundDestinations(effectiveQuestion)
            ?: QueryProcessor.aliasMatcher?.resolveCompoundDestinations(effectiveQuestion)
        if (compoundCheck != null && compoundCheck.origin != null) {
            val lower = effectiveQuestion.lowercase(Locale.ROOT)
            val isRoutingQuery = lower.contains("get to") || lower.contains("go to") ||
                lower.contains("reach") || lower.contains("directions") ||
                lower.contains("from") || lower.contains("to") ||
                lower.contains("route") || lower.contains("way")
            if (isRoutingQuery) {
                return Answer(
                    namedOriginRoutingLimitationMessage(
                        compoundCheck.target.canonicalName,
                        compoundCheck.origin.canonicalName
                    ),
                    Source.LOCAL
                )
            }
        }

        // 5. DESTINATION, TRAVEL TIPS, BUDGET, SAFETY, AND GENERAL QUERIES
        val userId = try {
            if (Session.isLoggedIn(appContext)) Session.userId(appContext) else 0L
        } catch (_: Exception) {
            0L
        }

        val authToken = try {
            if (Session.isLoggedIn(appContext)) Session.authToken(appContext) else ""
        } catch (_: Exception) {
            ""
        }

        // Backend answer first when available (query.php connected to verified MySQL destinations/facts + Gemma synthesis)
        val backendResult = remote.ask(effectiveQuestion, userId, conversationHistory = conversationHistory, authToken = authToken)
        if (backendResult != null) {
            Log.d("AnswerRepository", "Backend returned: topic=${backendResult.topic}, specific=${backendResult.isSpecificTip}, ai=${backendResult.isAiGenerated}")

            // AI answer is PRIMARY: return directly if AI synthesized or specific verified tip
            if (backendResult.isAiGenerated || backendResult.isSpecificTip) {
                return Answer(backendResult.answer, Source.BACKEND)
            }

            // If backend had no specific tip, check SmallTalk fallback
            SmallTalk.reply(effectiveQuestion)?.let {
                return Answer(it, Source.SMALL_TALK)
            }

            // If query is about a known destination or requires destination data,
            // prevent misleading travel-tip fallback
            if (local.isDestinationQuery(effectiveQuestion) || classification.requiresDestinationData) {
                return Answer(DESTINATION_OFFLINE_MESSAGE, Source.LOCAL)
            }

            // Check local SQLite as fallback
            val localTip = withContext(Dispatchers.Default) {
                local.processQuery(effectiveQuestion)
            }
            if (localTip != null) {
                return Answer(localTip.answer, Source.LOCAL)
            }

            // Return backend's general answer
            return Answer(backendResult.answer, Source.BACKEND)
        }

        // 6. LOCAL FALLBACK when backend is unavailable (offline, network error, timeout)
        Log.d("AnswerRepository", "Backend unavailable; using local fallback for '$effectiveQuestion'")

        // SmallTalk fallback
        SmallTalk.reply(effectiveQuestion)?.let {
            return Answer(it, Source.SMALL_TALK)
        }

        // Destination offline protection
        if (local.isDestinationQuery(effectiveQuestion) || classification.requiresDestinationData) {
            return Answer(DESTINATION_OFFLINE_MESSAGE, Source.LOCAL)
        }

        // Local SQLite travel tips database
        val localTip = withContext(Dispatchers.Default) {
            local.processQuery(effectiveQuestion)
        }
        if (localTip != null) {
            return Answer(localTip.answer, Source.LOCAL)
        }

        // Friendly no answer fallback
        val noAnswer = getStringSafe(
            R.string.no_answer,
            "I don't have an answer for that yet. Try asking about safety, transport, money, phrases, food, hotels or emergencies. In an emergency, call 112."
        )
        return Answer(noAnswer, Source.NONE)
    }

    private fun detectOutOfScopeDestination(query: String): String? {
        val lower = query.lowercase(Locale.ROOT)
        val outOfScopeCities = listOf(
            "ooty" to "Ooty",
            "udhagamandalam" to "Ooty",
            "coimbatore" to "Coimbatore",
            "bengaluru" to "Bengaluru",
            "bangalore" to "Bengaluru",
            "madurai" to "Madurai",
            "pondicherry" to "Pondicherry",
            "puducherry" to "Pondicherry",
            "kodaikanal" to "Kodaikanal",
            "trichy" to "Trichy",
            "tiruchirappalli" to "Trichy",
            "salem" to "Salem",
            "vellore" to "Vellore",
            "kanyakumari" to "Kanyakumari",
            "mysore" to "Mysuru",
            "mysuru" to "Mysuru",
            "munnar" to "Munnar",
            "tirupati" to "Tirupati"
        )
        for ((token, displayName) in outOfScopeCities) {
            if (Regex("\\b${Regex.escape(token)}\\b").containsMatchIn(lower)) {
                return displayName
            }
        }
        return null
    }

    private fun extractNearbyCategory(query: String): String? {
        val lower = query.lowercase(Locale.ROOT)
        return when {
            Regex("\\b(?:shopping\\s+malls?|malls?)\\b").containsMatchIn(lower) -> "Shopping Mall"
            Regex("\\bbeach(?:es)?\\b").containsMatchIn(lower) -> "Beach"
            Regex("\\btemples?\\b").containsMatchIn(lower) -> "Temple"
            Regex("\\bmuseums?\\b").containsMatchIn(lower) -> "Museum"
            Regex("\\bparks?\\b").containsMatchIn(lower) -> "Park"
            Regex("\\bchurch(?:es)?\\b").containsMatchIn(lower) -> "Church"
            else -> null
        }
    }

    private fun buildFareFollowUp(ctx: RouteContext): String {
        val routeLabel = if (!ctx.origin.isNullOrBlank()) "${ctx.origin} → ${ctx.destination}" else ctx.destination
        if (!ctx.estimatedFare.isNullOrBlank()) {
            return "For $routeLabel, the estimated fare is ${ctx.estimatedFare}.\n\n(Note: GTFS does not include exact ticket pricing; this is an approximate Chennai MTC/CMRL estimate.)"
        }
        val parts = mutableListOf<String>()
        if (ctx.busCount > 0) {
            val minBus = ctx.busCount * 10
            val maxBus = ctx.busCount * 35
            parts.add("MTC Bus (${ctx.busCount} leg${if (ctx.busCount > 1) "s" else ""}): approx. ₹$minBus–₹$maxBus (ordinary/deluxe)")
        }
        if (ctx.hasMetro) {
            parts.add("CMRL Metro: approx. ₹10–₹50 depending on distance")
        }
        return if (parts.isNotEmpty()) {
            "I don't have verified fare data for $routeLabel in the database, but a typical Chennai estimate is:\n• ${parts.joinToString("\n• ")}"
        } else {
            "I don't have verified fare data for this route (typical MTC bus fares are approx. ₹10–₹35 per leg)."
        }
    }

    private fun buildTimeFollowUp(ctx: RouteContext): String {
        val routeLabel = if (!ctx.origin.isNullOrBlank()) "${ctx.origin} → ${ctx.destination}" else ctx.destination
        if (ctx.estimatedMinutes != null) {
            return "Estimated travel time for $routeLabel is approx. ~${ctx.estimatedMinutes} mins (depending on Chennai traffic)."
        }
        val busMin = ctx.busCount * 25
        val busMax = ctx.busCount * 40 + if (ctx.busCount > 1) 10 else 0
        return if (ctx.hasMetro && ctx.busCount == 0) {
            "Estimated CMRL Metro travel time for $routeLabel is approx. 15–40 mins."
        } else {
            "Estimated travel time for $routeLabel is approx. $busMin–$busMax mins depending on traffic and transfer wait times."
        }
    }

    private fun getStringSafe(resId: Int, defaultStr: String): String {
        return try {
            appContext.getString(resId) ?: defaultStr
        } catch (_: Exception) {
            defaultStr
        }
    }
}
