package com.example.tourcompanion

import java.util.Locale
import java.util.regex.Pattern

object TextNormalizer {

    data class NormalizationResult(
        val spokenText: String,
        val originalText: String,
        val wordOffsetMap: List<Pair<Int, Int>>
    )

    fun normalize(
        text: String,
        languageCode: String = "en",
        semmozhiRespelling: String = "Sem-moh-zhee"
    ): NormalizationResult {
        if (text.isBlank()) {
            return NormalizationResult("", text, emptyList())
        }

        var result = stripEmojisAndMarkdown(text)
        val lang = languageCode.lowercase(Locale.ROOT)

        // Replace Semmozhi name pronunciation
        result = replaceName(result, lang, semmozhiRespelling)

        // Common terms & numbers expansion
        result = expandCommonTerms(result)

        // Build word offset mapping for range callback highlighting
        val (spoken, offsets) = buildSpokenAndOffsets(text, result)

        return NormalizationResult(
            spokenText = spoken,
            originalText = text,
            wordOffsetMap = offsets
        )
    }

    private fun stripEmojisAndMarkdown(text: String): String {
        // Strip markdown *, #, _, ~, `, >
        var clean = text.replace(Regex("[*#_~`>]"), " ")

        // Strip emojis (surrogate pairs and emoji unicode blocks)
        val emojiPattern = Pattern.compile(
            "[\\uD83C-\\uDBFF\\uDC00-\\uDFFF]+|[\\u2600-\\u27BF]",
            Pattern.UNICODE_CASE
        )
        clean = emojiPattern.matcher(clean).replaceAll("")

        return clean.replace(Regex("\\s+"), " ").trim()
    }

    private fun replaceName(text: String, lang: String, customEnglishRespelling: String): String {
        val namePattern = Regex("(?i)\\bSemmozhi\\b")
        val replacement = when {
            lang.startsWith("ta") -> "செம்மொழி"
            lang.startsWith("hi") -> "सेम्मोझी"
            else -> if (customEnglishRespelling.isNotBlank()) customEnglishRespelling else "Sem-moh-zhee"
        }
        return text.replace(namePattern, replacement)
    }

    private fun expandCommonTerms(text: String): String {
        var t = text
            .replace(Regex("(?i)\\bMTC\\b"), "M T C")
            .replace(Regex("(?i)\\bCMRL\\b"), "C M R L")
            .replace(Regex("(?i)\\bT\\.\\s*Nagar\\b"), "T Nagar")
            .replace(Regex("(?i)\\b112\\b"), "one one two")

        // Currency: ₹50 or Rs. 50 -> 50 rupees
        t = t.replace(Regex("₹\\s*(\\d+)"), "$1 rupees")
        t = t.replace(Regex("(?i)Rs\\.\\s*(\\d+)"), "$1 rupees")

        // Distance / Time units: 5km -> 5 kilometers, 10min -> 10 minutes
        t = t.replace(Regex("(\\d+)\\s*km\\b", RegexOption.IGNORE_CASE), "$1 kilometers")
        t = t.replace(Regex("(\\d+)\\s*min\\b", RegexOption.IGNORE_CASE), "$1 minutes")

        // Time format: 9:30 AM -> 9 30 AM
        t = t.replace(Regex("(\\d{1,2}):(\\d{2})\\s*(AM|PM|am|pm)"), "$1 $2 $3")

        return t
    }

    private fun buildSpokenAndOffsets(original: String, spoken: String): Pair<String, List<Pair<Int, Int>>> {
        val origWords = original.split(" ")
        val spokenWords = spoken.split(" ")

        val offsets = mutableListOf<Pair<Int, Int>>()
        var origCharIdx = 0

        for (i in origWords.indices) {
            val w = origWords[i]
            val start = original.indexOf(w, origCharIdx)
            if (start != -1) {
                val end = start + w.length
                offsets.add(Pair(start, end))
                origCharIdx = end
            } else {
                offsets.add(Pair(origCharIdx, origCharIdx + w.length))
            }
        }

        return Pair(spoken, offsets)
    }
}
