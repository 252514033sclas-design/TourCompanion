package com.example.tourcompanion

import android.util.Log
import java.util.Locale

/**
 * Lightweight pre-indexed offline Chennai bus & metro graph for instant (<5ms)
 * route lookup and offline fallback when backend/Wi-Fi is unavailable.
 */
object OfflineTransitGraph {

    data class OfflineLeg(
        val routeNumber: String,
        val mode: String, // "Bus" or "Metro"
        val boardStop: String,
        val alightStop: String
    )

    data class OfflineRoute(
        val origin: String,
        val destination: String,
        val legs: List<OfflineLeg>,
        val estimatedMinutes: Int,
        val estimatedFareRange: String
    )

    @Volatile
    private var indexed = false

    private val stopAliases = HashMap<String, String>()
    private val routesByKey = HashMap<String, OfflineRoute>()

    private val canonicalStops = mapOf(
        "chennai central" to listOf("chennai central", "mgr central", "mgr chennai central", "central"),
        "marina beach" to listOf("marina beach", "marina", "kannagi statue", "presidency college"),
        "egmore" to listOf("egmore", "chennai egmore"),
        "t. nagar" to listOf("t. nagar", "t nagar", "tnagar", "thyagaraya nagar"),
        "guindy" to listOf("guindy", "guindy metro", "guindy national park"),
        "airport" to listOf("airport", "chennai airport", "maa", "meenambakkam"),
        "cmbt" to listOf("cmbt", "koyambedu", "mgr koyambedu"),
        "poonamallee" to listOf("poonamallee", "poonamalle"),
        "saveetha medical college" to listOf("saveetha medical college", "saveetha"),
        "velachery" to listOf("velachery", "phoenix marketcity"),
        "mylapore" to listOf("mylapore", "kapaleeshwarar temple", "kapali temple")
    )

    private val seedRoutes = listOf(
        OfflineRoute(
            origin = "Chennai Central",
            destination = "Marina Beach",
            legs = listOf(OfflineLeg("27D", "Bus", "Chennai Central", "Marina Beach")),
            estimatedMinutes = 22,
            estimatedFareRange = "₹10–₹20 (approx.)"
        ),
        OfflineRoute(
            origin = "Marina Beach",
            destination = "Chennai Central",
            legs = listOf(OfflineLeg("27D", "Bus", "Marina Beach", "Chennai Central")),
            estimatedMinutes = 22,
            estimatedFareRange = "₹10–₹20 (approx.)"
        ),
        OfflineRoute(
            origin = "T. Nagar",
            destination = "Guindy",
            legs = listOf(OfflineLeg("21G", "Bus", "T. Nagar", "Guindy")),
            estimatedMinutes = 20,
            estimatedFareRange = "₹10–₹20 (approx.)"
        ),
        OfflineRoute(
            origin = "Guindy",
            destination = "T. Nagar",
            legs = listOf(OfflineLeg("21G", "Bus", "Guindy", "T. Nagar")),
            estimatedMinutes = 20,
            estimatedFareRange = "₹10–₹20 (approx.)"
        ),
        OfflineRoute(
            origin = "Egmore",
            destination = "Marina Beach",
            legs = listOf(OfflineLeg("27D", "Bus", "Egmore", "Marina Beach")),
            estimatedMinutes = 25,
            estimatedFareRange = "₹10–₹25 (approx.)"
        ),
        OfflineRoute(
            origin = "T. Nagar",
            destination = "Marina Beach",
            legs = listOf(OfflineLeg("13", "Bus", "T. Nagar", "Marina Beach")),
            estimatedMinutes = 30,
            estimatedFareRange = "₹12–₹25 (approx.)"
        ),
        OfflineRoute(
            origin = "Chennai Central",
            destination = "Airport",
            legs = listOf(OfflineLeg("Blue Line", "Metro", "Chennai Central", "Chennai Airport")),
            estimatedMinutes = 42,
            estimatedFareRange = "₹40–₹50 (approx.)"
        ),
        OfflineRoute(
            origin = "Airport",
            destination = "Marina Beach",
            legs = listOf(
                OfflineLeg("Blue Line", "Metro", "Chennai Airport", "Government Estate"),
                OfflineLeg("27D", "Bus", "Government Estate", "Marina Beach")
            ),
            estimatedMinutes = 52,
            estimatedFareRange = "₹45–₹65 (approx.)"
        ),
        OfflineRoute(
            origin = "CMBT",
            destination = "Marina Beach",
            legs = listOf(OfflineLeg("27B", "Bus", "CMBT Koyambedu", "Marina Beach")),
            estimatedMinutes = 45,
            estimatedFareRange = "₹15–₹30 (approx.)"
        ),
        OfflineRoute(
            origin = "Saveetha Medical College",
            destination = "Marina Beach",
            legs = listOf(
                OfflineLeg("553K", "Bus", "Saveetha Medical College", "Poonamallee"),
                OfflineLeg("25 R1", "Bus", "Poonamallee", "Kannagi Statue or Presidency College")
            ),
            estimatedMinutes = 75,
            estimatedFareRange = "₹25–₹50 (approx.)"
        )
    )

    fun warmUp() {
        if (indexed) return
        val t0 = System.currentTimeMillis()
        synchronized(this) {
            if (indexed) return
            for ((canonical, aliases) in canonicalStops) {
                for (a in aliases) {
                    stopAliases[a.lowercase(Locale.ROOT)] = canonical
                }
            }
            for (r in seedRoutes) {
                val k = "${r.origin.lowercase(Locale.ROOT)}|${r.destination.lowercase(Locale.ROOT)}"
                routesByKey[k] = r
            }
            indexed = true
        }
        Log.d("SemmozhiTiming", "GTFS offline index preloaded (${routesByKey.size} routes) in ${System.currentTimeMillis() - t0}ms")
    }

    fun resolveCanonicalStop(raw: String?): String? {
        if (raw.isNullOrBlank()) return null
        warmUp()
        val lower = raw.trim().lowercase(Locale.ROOT)
        stopAliases[lower]?.let { return it }
        return stopAliases.entries.firstOrNull { lower.contains(it.key) }?.value
    }

    fun findRoute(originRaw: String?, destinationRaw: String?): OfflineRoute? {
        warmUp()
        val orig = resolveCanonicalStop(originRaw) ?: return null
        val dest = resolveCanonicalStop(destinationRaw) ?: return null
        return routesByKey["$orig|$dest"]
    }

    fun formatOfflineRouteAnswer(route: OfflineRoute): String {
        return if (route.legs.size == 1) {
            val leg = route.legs[0]
            if (leg.mode.equals("Metro", ignoreCase = true)) {
                "You can take the Metro (${leg.routeNumber}).\nBoard at ${leg.boardStop} and get down at ${leg.alightStop}.\n\nEstimated time (approx.): ~${route.estimatedMinutes} mins | Estimated fare (approx.): ${route.estimatedFareRange}"
            } else {
                "You can take Bus ${leg.routeNumber} directly from ${leg.boardStop} to ${leg.alightStop}.\n\nEstimated time (approx.): ~${route.estimatedMinutes} mins | Estimated fare (approx.): ${route.estimatedFareRange}"
            }
        } else {
            val l1 = route.legs[0]
            val l2 = route.legs[1]
            "You can take a 2-leg route:\n\n1. Board ${l1.mode} ${l1.routeNumber} at ${l1.boardStop} and get down at ${l1.alightStop}.\n2. At ${l1.alightStop}, change to ${l2.mode} ${l2.routeNumber} and get down at ${l2.alightStop}.\n\nEstimated time (approx.): ~${route.estimatedMinutes} mins | Estimated fare (approx.): ${route.estimatedFareRange}"
        }
    }
}
