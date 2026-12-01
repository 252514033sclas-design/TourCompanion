package com.example.tourcompanion

import android.content.Context
import android.media.MediaPlayer
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.speech.tts.TextToSpeech
import android.speech.tts.UtteranceProgressListener
import java.util.Locale

/**
 * Speaks sentences containing "Semmozhi" by splitting them into TEXT and NAME segments:
 * - TEXT segments use the caller's main [TextToSpeech] voice with word-range reveal & lip-sync.
 * - NAME segments use, in priority order:
 *   1) bundled `res/raw/semmozhi_name` recording via preloaded [MediaPlayer],
 *   2) a secondary offline `ta-IN` [TextToSpeech] instance saying "செம்மொழி",
 *   3) fallback respelling in the main [TextToSpeech] voice.
 */
class NameSpeaker(context: Context) {

    interface Callback {
        fun onWordRange(displayStart: Int, displayEnd: Int) {}
        fun onViseme(viseme: SemmozhiAvatarView.Viseme) {}
        fun onDone() {}
        fun onError() {}
    }

    private val appContext = context.applicationContext
    private val mainHandler = Handler(Looper.getMainLooper())
    private val controller = NamePlaybackController()

    private var mediaPlayer: MediaPlayer? = null
    private var hasRecording = false

    private var tamilTts: TextToSpeech? = null
    private var tamilReady = false
    private var tamilLanguageAvailable = false

    private var activeMainTts: TextToSpeech? = null
    private var activeLanguageCode: String = "en"
    private var activeCallback: Callback? = null

    init {
        preloadRecording()
        initTamilTts()
    }

    private fun preloadRecording() {
        val resId = appContext.resources.getIdentifier(
            "semmozhi_name", "raw", appContext.packageName
        )
        if (resId == 0) {
            hasRecording = false
            return
        }
        try {
            val mp = MediaPlayer.create(appContext, resId)
            if (mp != null) {
                mediaPlayer = mp
                hasRecording = true
            }
        } catch (_: Exception) {
            hasRecording = false
        }
    }

    private fun initTamilTts() {
        tamilTts = TextToSpeech(appContext) { status ->
            if (status == TextToSpeech.SUCCESS) {
                val tts = tamilTts ?: return@TextToSpeech
                val taLocale = Locale("ta", "IN")
                val res = tts.setLanguage(taLocale)
                tamilLanguageAvailable =
                    res != TextToSpeech.LANG_MISSING_DATA && res != TextToSpeech.LANG_NOT_SUPPORTED
                tamilReady = true
                if (tamilLanguageAvailable) {
                    applyTamilPrefs(tts)
                }
            } else {
                tamilReady = false
                tamilLanguageAvailable = false
            }
        }
    }

    fun refreshTamilVoicePrefs() {
        val tts = tamilTts ?: return
        if (tamilReady && tamilLanguageAvailable) {
            applyTamilPrefs(tts)
        }
    }

    private fun applyTamilPrefs(tts: TextToSpeech) {
        val savedName = VoicePrefs.getVoiceName(appContext, "ta")
        if (savedName != null) {
            tts.voices?.firstOrNull { it.name == savedName }?.let { tts.voice = it }
        }
        tts.setPitch(VoicePrefs.getPitch(appContext, "ta"))
        tts.setSpeechRate(VoicePrefs.getRate(appContext, "ta"))
    }

    fun hasTamilVoice(): Boolean {
        if (tamilReady) return tamilLanguageAvailable
        return tamilTts?.voices?.any { it.locale.language.equals("ta", ignoreCase = true) } == true
    }

    fun currentSource(): NameVoiceSource = NameSourceResolver.resolve(
        hasRecording = hasRecording,
        useTamilForName = VoicePrefs.isUseTamilForName(appContext),
        hasTamilVoice = hasTamilVoice()
    )

    fun isSpeaking(): Boolean = controller.isSpeaking

    fun speak(
        mainTts: TextToSpeech,
        text: String,
        languageCode: String,
        callback: Callback
    ) {
        stop()

        activeMainTts = mainTts
        activeLanguageCode = languageCode
        activeCallback = callback

        val source = currentSource()
        val segments = NameSegmenter.segment(text, languageCode)
        val hasNameSegment = segments.any { it is SpeechSegment.Name }

        if (!hasNameSegment || source == NameVoiceSource.FALLBACK) {
            speakFallbackWhole(mainTts, text, languageCode, callback)
            return
        }

        val sessionId = controller.start(segments)
        val first = controller.currentSegment(sessionId)
        if (first == null) {
            callback.onDone()
            return
        }
        playSegment(sessionId, first)
    }

    private fun speakFallbackWhole(
        mainTts: TextToSpeech,
        text: String,
        languageCode: String,
        callback: Callback
    ) {
        val respelling = VoicePrefs.getSemmozhiRespelling(appContext, languageCode)
        val normalized = TextNormalizer.normalize(text, languageCode, respelling)
        val spoken = normalized.spokenText
        val sessionId = controller.start(listOf(SpeechSegment.Text(text, 0, text.length)))
        val utteranceId = "fallback_$sessionId"

        mainTts.setOnUtteranceProgressListener(object : UtteranceProgressListener() {
            override fun onStart(id: String?) {}

            override fun onDone(id: String?) {
                if (id != utteranceId) return
                mainHandler.post {
                    if (controller.sessionId != sessionId) return@post
                    controller.advance(sessionId)
                    callback.onViseme(SemmozhiAvatarView.Viseme.REST)
                    callback.onDone()
                }
            }

            @Deprecated("Deprecated in Java")
            override fun onError(id: String?) {
                if (id != utteranceId) return
                mainHandler.post {
                    if (controller.sessionId != sessionId) return@post
                    controller.interrupt()
                    callback.onViseme(SemmozhiAvatarView.Viseme.REST)
                    callback.onError()
                }
            }

            override fun onRangeStart(id: String?, start: Int, end: Int, frame: Int) {
                if (id != utteranceId) return
                mainHandler.post {
                    if (controller.sessionId != sessionId || !controller.isSpeaking) return@post
                    val (origStart, origEnd) = mapSpokenRangeToOriginal(
                        original = text,
                        spoken = spoken,
                        wordOffsetMap = normalized.wordOffsetMap,
                        start = start,
                        end = end
                    )
                    callback.onWordRange(origStart, origEnd)
                    if (origStart in 0 until text.length && origEnd <= text.length && origStart < origEnd) {
                        val word = text.substring(origStart, origEnd)
                        callback.onViseme(VisemeMapper.mapWordToViseme(word, languageCode))
                    }
                }
            }
        })
        mainTts.speak(spoken, TextToSpeech.QUEUE_FLUSH, null, utteranceId)
    }

    private fun mapSpokenRangeToOriginal(
        original: String,
        spoken: String,
        wordOffsetMap: List<Pair<Int, Int>>,
        start: Int,
        end: Int
    ): Pair<Int, Int> {
        if (spoken == original) {
            val s = start.coerceIn(0, original.length)
            val e = end.coerceIn(s, original.length)
            return s to e
        }
        val safeStart = start.coerceIn(0, spoken.length)
        val wordIdx = spoken.substring(0, safeStart).count { it == ' ' }
        return wordOffsetMap.getOrElse(wordIdx) {
            val s = start.coerceIn(0, original.length)
            val e = end.coerceIn(s, original.length)
            s to e
        }
    }

    private fun playSegment(sessionId: Int, segment: SpeechSegment) {
        if (controller.sessionId != sessionId || !controller.isSpeaking) return
        when (segment) {
            is SpeechSegment.Text -> playTextSegment(sessionId, segment)
            is SpeechSegment.Name -> playNameSegment(sessionId, segment)
        }
    }

    private fun playTextSegment(sessionId: Int, segment: SpeechSegment.Text) {
        val tts = activeMainTts ?: run {
            finishSession(sessionId, isError = true)
            return
        }
        val utteranceId = "seg_${sessionId}_${controller.currentIndex}"
        tts.setOnUtteranceProgressListener(object : UtteranceProgressListener() {
            override fun onStart(id: String?) {}

            override fun onDone(id: String?) {
                if (id != utteranceId) return
                mainHandler.post { advanceToNext(sessionId) }
            }

            @Deprecated("Deprecated in Java")
            override fun onError(id: String?) {
                if (id != utteranceId) return
                mainHandler.post { advanceToNext(sessionId) }
            }

            override fun onRangeStart(id: String?, start: Int, end: Int, frame: Int) {
                if (id != utteranceId) return
                mainHandler.post {
                    if (controller.sessionId != sessionId || !controller.isSpeaking) return@post
                    val (origStart, origEnd) = NameSegmenter.mapRangeToDisplay(segment, start, end)
                    activeCallback?.onWordRange(origStart, origEnd)
                    if (start >= 0 && end <= segment.spokenText.length && start < end) {
                        val word = segment.spokenText.substring(start, end)
                        activeCallback?.onViseme(
                            VisemeMapper.mapWordToViseme(word, activeLanguageCode)
                        )
                    }
                }
            }
        })
        tts.speak(segment.spokenText, TextToSpeech.QUEUE_FLUSH, null, utteranceId)
    }

    private fun playNameSegment(sessionId: Int, segment: SpeechSegment.Name) {
        activeCallback?.onWordRange(segment.displayStart, segment.displayEnd)
        when (currentSource()) {
            NameVoiceSource.RECORDING -> playNameRecording(sessionId)
            NameVoiceSource.TAMIL_TTS -> playNameTamilTts(sessionId)
            NameVoiceSource.FALLBACK -> advanceToNext(sessionId)
        }
    }

    private fun playNameRecording(sessionId: Int) {
        val mp = mediaPlayer ?: run {
            playNameTamilTts(sessionId)
            return
        }
        val durationMs = runCatching { mp.duration.toLong() }.getOrDefault(500L).coerceAtLeast(250L)
        scheduleNameVisemes(sessionId, durationMs)
        try {
            mp.setOnCompletionListener {
                mainHandler.post { advanceToNext(sessionId) }
            }
            mp.setOnErrorListener { _, _, _ ->
                mainHandler.post { advanceToNext(sessionId) }
                true
            }
            if (mp.isPlaying) mp.pause()
            mp.seekTo(0)
            mp.start()
        } catch (_: Exception) {
            advanceToNext(sessionId)
        }
    }

    private fun playNameTamilTts(sessionId: Int) {
        val tts = tamilTts
        if (tts == null || !tamilReady || !tamilLanguageAvailable) {
            advanceToNext(sessionId)
            return
        }
        applyTamilPrefs(tts)
        val rate = VoicePrefs.getRate(appContext, "ta").coerceIn(0.5f, 2.0f)
        val estimatedMs = (560f / rate).toLong()
        scheduleNameVisemes(sessionId, estimatedMs)

        val utteranceId = "name_${sessionId}_${controller.currentIndex}"
        tts.setOnUtteranceProgressListener(object : UtteranceProgressListener() {
            override fun onStart(id: String?) {}

            override fun onDone(id: String?) {
                if (id != utteranceId) return
                mainHandler.post { advanceToNext(sessionId) }
            }

            @Deprecated("Deprecated in Java")
            override fun onError(id: String?) {
                if (id != utteranceId) return
                mainHandler.post { advanceToNext(sessionId) }
            }
        })
        tts.speak("செம்மொழி", TextToSpeech.QUEUE_FLUSH, null, utteranceId)
    }

    private fun scheduleNameVisemes(sessionId: Int, durationMs: Long) {
        val timeline = NameSourceResolver.buildNameVisemeTimeline(durationMs)
        for (step in timeline) {
            mainHandler.postDelayed({
                if (controller.sessionId == sessionId && controller.isSpeaking) {
                    activeCallback?.onViseme(step.viseme)
                }
            }, step.delayMs)
        }
    }

    private fun advanceToNext(sessionId: Int) {
        if (controller.sessionId != sessionId || !controller.isSpeaking) return
        val next = controller.advance(sessionId)
        if (next != null) {
            playSegment(sessionId, next)
        } else {
            finishSession(sessionId, isError = false)
        }
    }

    private fun finishSession(sessionId: Int, isError: Boolean) {
        if (controller.sessionId != sessionId) return
        activeCallback?.onViseme(SemmozhiAvatarView.Viseme.REST)
        if (isError) {
            activeCallback?.onError()
        } else {
            activeCallback?.onDone()
        }
    }

    fun stop() {
        controller.interrupt()
        mainHandler.removeCallbacksAndMessages(null)
        try {
            activeMainTts?.stop()
        } catch (_: Exception) {
        }
        try {
            tamilTts?.stop()
        } catch (_: Exception) {
        }
        try {
            mediaPlayer?.let {
                if (it.isPlaying) it.pause()
                it.seekTo(0)
            }
        } catch (_: Exception) {
        }
        activeCallback?.onViseme(SemmozhiAvatarView.Viseme.REST)
    }

    fun shutdown() {
        stop()
        try {
            tamilTts?.shutdown()
        } catch (_: Exception) {
        }
        tamilTts = null
        try {
            mediaPlayer?.release()
        } catch (_: Exception) {
        }
        mediaPlayer = null
    }
}
