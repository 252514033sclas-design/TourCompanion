package com.example.tourcompanion

import java.util.Locale

sealed class SpeechSegment {
    abstract val displayStart: Int
    abstract val displayEnd: Int

    data class Text(
        val spokenText: String,
        override val displayStart: Int,
        override val displayEnd: Int
    ) : SpeechSegment()

    data class Name(
        val matchedText: String,
        override val displayStart: Int,
        override val displayEnd: Int
    ) : SpeechSegment()
}

enum class NameVoiceSource(val label: String) {
    RECORDING("Bundled recording"),
    TAMIL_TTS("Tamil voice (ta-IN)"),
    FALLBACK("Fallback respelling")
}

data class NameVisemeStep(
    val viseme: SemmozhiAvatarView.Viseme,
    val delayMs: Long
)

object NameSegmenter {

    private val NAME_REGEX = Regex("Semmozhi|செம்மொழி|सेम्मोझी", RegexOption.IGNORE_CASE)

    /**
     * Splits [text] into alternating [SpeechSegment.Text] and [SpeechSegment.Name] segments.
     * When [languageCode] is Tamil ("ta"), returns a single [SpeechSegment.Text] without splitting
     * because the Tamil voice already pronounces "செம்மொழி" natively.
     */
    fun segment(text: String, languageCode: String): List<SpeechSegment> {
        if (text.isEmpty()) return emptyList()
        if (languageCode.lowercase(Locale.ROOT).startsWith("ta")) {
            return listOf(SpeechSegment.Text(text, 0, text.length))
        }

        val matches = NAME_REGEX.findAll(text).toList()
        if (matches.isEmpty()) {
            return listOf(SpeechSegment.Text(text, 0, text.length))
        }

        val result = mutableListOf<SpeechSegment>()
        var cursor = 0

        for (match in matches) {
            if (match.range.first > cursor) {
                addTrimmedTextSegment(result, text, cursor, match.range.first)
            }
            result.add(
                SpeechSegment.Name(
                    matchedText = match.value,
                    displayStart = match.range.first,
                    displayEnd = match.range.last + 1
                )
            )
            cursor = match.range.last + 1
        }

        if (cursor < text.length) {
            addTrimmedTextSegment(result, text, cursor, text.length)
        }

        return result
    }

    private fun addTrimmedTextSegment(
        out: MutableList<SpeechSegment>,
        fullText: String,
        rawStart: Int,
        rawEnd: Int
    ) {
        var s = rawStart
        var e = rawEnd
        while (s < e && fullText[s].isWhitespace()) s++
        while (e > s && fullText[e - 1].isWhitespace()) e--
        if (s < e) {
            out.add(
                SpeechSegment.Text(
                    spokenText = fullText.substring(s, e),
                    displayStart = s,
                    displayEnd = e
                )
            )
        }
    }

    /**
     * Maps a local [localStart]..[localEnd] range within [segment] back to character offsets
     * in the original displayed string.
     */
    fun mapRangeToDisplay(segment: SpeechSegment, localStart: Int, localEnd: Int): Pair<Int, Int> {
        return when (segment) {
            is SpeechSegment.Name -> segment.displayStart to segment.displayEnd
            is SpeechSegment.Text -> {
                val len = segment.spokenText.length
                val clampedStart = localStart.coerceIn(0, len)
                val clampedEnd = localEnd.coerceIn(clampedStart, len)
                (segment.displayStart + clampedStart) to (segment.displayStart + clampedEnd)
            }
        }
    }
}

object NameSourceResolver {

    fun resolve(
        hasRecording: Boolean,
        useTamilForName: Boolean,
        hasTamilVoice: Boolean
    ): NameVoiceSource = when {
        hasRecording -> NameVoiceSource.RECORDING
        useTamilForName && hasTamilVoice -> NameVoiceSource.TAMIL_TTS
        else -> NameVoiceSource.FALLBACK
    }

    /**
     * Builds the fixed viseme timeline for "Semmozhi" (`E -> M -> O -> E -> REST`)
     * scaled across [durationMs].
     */
    fun buildNameVisemeTimeline(durationMs: Long): List<NameVisemeStep> {
        val total = durationMs.coerceAtLeast(200L)
        return listOf(
            NameVisemeStep(SemmozhiAvatarView.Viseme.E, 0L),
            NameVisemeStep(SemmozhiAvatarView.Viseme.M, (total * 0.25).toLong()),
            NameVisemeStep(SemmozhiAvatarView.Viseme.O, (total * 0.50).toLong()),
            NameVisemeStep(SemmozhiAvatarView.Viseme.E, (total * 0.75).toLong()),
            NameVisemeStep(SemmozhiAvatarView.Viseme.REST, total)
        )
    }
}

/**
 * Pure-Kotlin state machine tracking sequential segment playback and interruption.
 */
class NamePlaybackController {
    var sessionId: Int = 0
        private set
    var isSpeaking: Boolean = false
        private set
    var segments: List<SpeechSegment> = emptyList()
        private set
    var currentIndex: Int = -1
        private set

    fun start(newSegments: List<SpeechSegment>): Int {
        sessionId += 1
        segments = newSegments
        if (newSegments.isEmpty()) {
            isSpeaking = false
            currentIndex = -1
        } else {
            isSpeaking = true
            currentIndex = 0
        }
        return sessionId
    }

    fun currentSegment(forSessionId: Int): SpeechSegment? {
        if (!isSpeaking || forSessionId != sessionId) return null
        return segments.getOrNull(currentIndex)
    }

    /**
     * Advances to the next segment if [forSessionId] matches the active session.
     * Returns the next [SpeechSegment] or null if playback has finished or been interrupted.
     */
    fun advance(forSessionId: Int): SpeechSegment? {
        if (!isSpeaking || forSessionId != sessionId) return null
        val next = currentIndex + 1
        return if (next < segments.size) {
            currentIndex = next
            segments[next]
        } else {
            isSpeaking = false
            currentIndex = -1
            null
        }
    }

    fun interrupt(): Int {
        sessionId += 1
        isSpeaking = false
        currentIndex = -1
        segments = emptyList()
        return sessionId
    }
}
