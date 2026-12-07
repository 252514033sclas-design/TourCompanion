package com.example.tourcompanion

import java.util.Locale

/**
 * Normalizes messy GTFS/MySQL stop and destination display names consistently across the app.
 */
object NameFormatter {

    private val MULTI_SPACE_REGEX = Regex("\\s+")
    private val TRAILING_DIGITS_REGEX = Regex("(?<=[A-Za-z])\\d+$")
    private val OR_CONNECTOR_REGEX = Regex("\\bOr\\b")

    /**
     * Cleans a raw stop/place name:
     * - Collapses extra whitespace
     * - Trims trailing digits attached to words (e.g., "Besantgarden1" -> "Besantgarden")
     * - Converts ALL-CAPS names to Title Case (e.g., "VADAPALANI" -> "Vadapalani")
     * - Fixes " Or " -> " or "
     */
    fun clean(raw: String?): String {
        if (raw.isNullOrBlank()) return ""
        var result = raw.trim().replace(MULTI_SPACE_REGEX, " ")
        result = result.replace(TRAILING_DIGITS_REGEX, "").trim()

        val letters = result.filter { it.isLetter() }
        if (letters.isNotEmpty() && letters.all { it.isUpperCase() }) {
            result = result.split(" ").joinToString(" ") { word ->
                if (word.isEmpty()) word
                else if (word.any { it.isDigit() } && word.length <= 4) word // e.g., "17D", "21G"
                else word.lowercase(Locale.ROOT).replaceFirstChar { ch ->
                    if (ch.isLowerCase()) ch.titlecase(Locale.ROOT) else ch.toString()
                }
            }
        }

        result = result.replace(OR_CONNECTOR_REGEX, "or")
        return result.replace(MULTI_SPACE_REGEX, " ").trim()
    }
}
