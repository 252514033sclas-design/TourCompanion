package com.example.tourcompanion

import java.text.Normalizer
import java.util.Locale
import java.util.regex.Pattern

/**
 * Domain model representing a verified alias from the destination_aliases table.
 */
data class DestinationAlias(
    val id: Int = 0,
    val destinationId: Int,
    val canonicalName: String,
    val alias: String,
    val language: String
)

/**
 * Result of matching an input query to a verified destination alias or canonical destination.
 */
data class AliasMatchResult(
    val destinationId: Int,
    val canonicalName: String,
    val matchedAlias: String,
    val language: String,
    val isExactMatch: Boolean
)

/**
 * Destination Alias Matcher
 *
 * Implements destination resolution using verified aliases stored in `destination_aliases`.
 * Guarantees:
 * 1. Safe Unicode normalization (NFC)
 * 2. Case-insensitivity for English
 * 3. Preservation of Tamil and Hindi scripts
 * 4. Token/phrase-boundary matching (prevents unsafe substring matching)
 * 5. Specificity ranking: exact alias match > longest alias match
 * 6. Ambiguity protection: ties between different destinations return null (unresolved)
 * 7. Canonical destination name fallback check
 * 8. Never invents or infers unverified destinations
 */
class DestinationAliasMatcher(
    private val aliases: List<DestinationAlias> = emptyList(),
    private val canonicalDestinations: Map<Int, String> = emptyMap()
) {

    /**
     * Resolves a user query to its canonical destination using verified aliases.
     *
     * @param query Raw user input query (e.g. "Mylapore temple", "வள்ளுவர் கோட்டம்")
     * @return [AliasMatchResult] with canonical destination ID and name, or null if unresolved
     */
    fun resolveDestination(query: String?): AliasMatchResult? {
        if (query.isNullOrBlank()) return null

        val normQuery = normalizeUnicode(query)
        val lowerQuery = normQuery.lowercase(Locale.ROOT)
        if (lowerQuery.isBlank()) return null

        // 1. Check exact alias match
        val exactMatches = mutableListOf<AliasMatchResult>()
        for (a in aliases) {
            val normAlias = normalizeUnicode(a.alias)
            val lowerAlias = normAlias.lowercase(Locale.ROOT)
            if (lowerQuery == lowerAlias) {
                exactMatches.add(
                    AliasMatchResult(
                        destinationId = a.destinationId,
                        canonicalName = resolveCanonicalName(a.destinationId, a.canonicalName),
                        matchedAlias = a.alias,
                        language = a.language,
                        isExactMatch = true
                    )
                )
            }
        }

        if (exactMatches.isNotEmpty()) {
            val firstDestId = exactMatches[0].destinationId
            val isConsistent = exactMatches.all { it.destinationId == firstDestId }
            if (isConsistent) {
                return exactMatches[0]
            }
            // Ambiguity between exact matches pointing to different destinations -> unresolved
            return null
        }

        // 2. Check phrase / token-boundary match
        data class ScoredMatch(val result: AliasMatchResult, val aliasLength: Int)
        val phraseMatches = mutableListOf<ScoredMatch>()

        for (a in aliases) {
            val normAlias = normalizeUnicode(a.alias)
            val lowerAlias = normAlias.lowercase(Locale.ROOT)
            if (lowerAlias.isBlank()) continue

            if (matchesTokenBoundary(lowerQuery, lowerAlias)) {
                phraseMatches.add(
                    ScoredMatch(
                        result = AliasMatchResult(
                            destinationId = a.destinationId,
                            canonicalName = resolveCanonicalName(a.destinationId, a.canonicalName),
                            matchedAlias = a.alias,
                            language = a.language,
                            isExactMatch = false
                        ),
                        aliasLength = normAlias.length
                    )
                )
            }
        }

        if (phraseMatches.isNotEmpty()) {
            // Sort by alias length descending (longest/highest-specificity match first)
            phraseMatches.sortByDescending { it.aliasLength }

            val bestLength = phraseMatches[0].aliasLength
            val topDestId = phraseMatches[0].result.destinationId

            // Ambiguity check: if two different destinations share the top alias length
            val hasAmbiguousTie = phraseMatches.any {
                it.aliasLength == bestLength && it.result.destinationId != topDestId
            }
            if (hasAmbiguousTie) {
                return null
            }

            return phraseMatches[0].result
        }

        // 3. Fallback: Check canonical destination names
        for ((destId, destName) in canonicalDestinations) {
            val normName = normalizeUnicode(destName)
            val lowerName = normName.lowercase(Locale.ROOT)
            if (lowerName.isBlank()) continue

            if (lowerQuery == lowerName || matchesTokenBoundary(lowerQuery, lowerName)) {
                return AliasMatchResult(
                    destinationId = destId,
                    canonicalName = destName,
                    matchedAlias = destName,
                    language = "en",
                    isExactMatch = (lowerQuery == lowerName)
                )
            }
        }

        return null
    }

    /**
     * Checks if a question mentions a known destination or verified alias.
     */
    fun isDestinationQuery(question: String?): Boolean {
        return resolveDestination(question) != null
    }

    private fun resolveCanonicalName(destinationId: Int, fallbackName: String): String {
        return canonicalDestinations[destinationId]?.takeIf { it.isNotBlank() }
            ?: fallbackName.takeIf { it.isNotBlank() }
            ?: "Destination #$destinationId"
    }

    private fun matchesTokenBoundary(text: String, token: String): Boolean {
        val escaped = Pattern.quote(token)
        // Match token bounded by whitespace, punctuation, Unicode word boundaries, or string boundaries
        val pattern = Pattern.compile(
            "(?:\\b|[\\s\\p{P}]|^)$escaped(?:\\b|[\\s\\p{P}]|$)",
            Pattern.CASE_INSENSITIVE or Pattern.UNICODE_CHARACTER_CLASS
        )
        return pattern.matcher(text).find()
    }

    private fun normalizeUnicode(text: String): String {
        return Normalizer.normalize(text, Normalizer.Form.NFC).trim()
    }

    companion object {
        /**
         * Creates a [DestinationAliasMatcher] from aliases retrieved via [DestinationApiClient].
         */
        fun fromAliases(
            aliases: List<DestinationAlias>,
            canonicalMap: Map<Int, String> = emptyMap()
        ): DestinationAliasMatcher {
            val fullCanonicalMap = canonicalMap.toMutableMap()
            for (a in aliases) {
                if (a.canonicalName.isNotBlank() && !fullCanonicalMap.containsKey(a.destinationId)) {
                    fullCanonicalMap[a.destinationId] = a.canonicalName
                }
            }
            return DestinationAliasMatcher(aliases, fullCanonicalMap)
        }
    }
}
