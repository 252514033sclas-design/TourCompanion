package com.example.tourcompanion

import android.content.Context
import android.os.Build
import android.speech.tts.TextToSpeech
import android.speech.tts.UtteranceProgressListener
import java.util.Locale

class AndroidTtsEngine(private val context: Context) : TtsEngine, TextToSpeech.OnInitListener {

    override val engineName: String = "Android System TTS"

    private var tts: TextToSpeech? = null
    private var isReady = false
    private var initCallback: ((Boolean) -> Unit)? = null
    private var currentListener: SpeechProgressListener? = null

    override fun init(onReady: (Boolean) -> Unit) {
        initCallback = onReady
        tts = TextToSpeech(context.applicationContext, this)
    }

    override fun onInit(status: Int) {
        isReady = (status == TextToSpeech.SUCCESS)
        if (isReady) {
            tts?.language = Locale.ENGLISH
        }
        initCallback?.invoke(isReady)
        initCallback = null
    }

    override fun speak(
        text: String,
        languageCode: String,
        utteranceId: String,
        listener: SpeechProgressListener
    ) {
        if (!isReady || tts == null) {
            listener.onError("TTS Engine not ready")
            return
        }

        currentListener = listener

        // Apply voice, pitch, and rate from VoicePrefs
        configureVoiceSettings(languageCode)

        // Normalize text & get offset map
        val respelling = VoicePrefs.getSemmozhiRespelling(context, languageCode)
        val normResult = TextNormalizer.normalize(text, languageCode, respelling)
        val spokenText = normResult.spokenText

        tts?.stop()

        tts?.setOnUtteranceProgressListener(object : UtteranceProgressListener() {
            override fun onStart(uttId: String?) {
                if (uttId == utteranceId) {
                    listener.onStart()
                }
            }

            override fun onDone(uttId: String?) {
                if (uttId == utteranceId) {
                    listener.onDone()
                }
            }

            @Deprecated("Deprecated in Java")
            override fun onError(uttId: String?) {
                if (uttId == utteranceId) {
                    listener.onError("TTS utterance error")
                }
            }

            override fun onRangeStart(uttId: String?, start: Int, end: Int, frame: Int) {
                if (uttId == utteranceId) {
                    // Map range if within bounds
                    if (start >= 0 && end <= spokenText.length) {
                        listener.onWordRange(start, end)
                    } else {
                        listener.onWordRange(start, end)
                    }
                }
            }
        })

        val params = android.os.Bundle().apply {
            putString(TextToSpeech.Engine.KEY_PARAM_UTTERANCE_ID, utteranceId)
        }

        tts?.speak(spokenText, TextToSpeech.QUEUE_FLUSH, params, utteranceId)
    }

    private fun configureVoiceSettings(languageCode: String) {
        val targetLocale = when {
            languageCode.startsWith("ta") -> Locale("ta", "IN")
            languageCode.startsWith("hi") -> Locale("hi", "IN")
            else -> Locale("en", "IN")
        }

        tts?.language = targetLocale

        // Try saved voice name if available
        val savedVoiceName = VoicePrefs.getVoiceName(context, languageCode)
        if (!savedVoiceName.isNullOrBlank()) {
            try {
                val match = tts?.voices?.firstOrNull { it.name == savedVoiceName }
                if (match != null) {
                    tts?.voice = match
                }
            } catch (e: Exception) {
                // Fallback to default locale
            }
        }

        val pitch = VoicePrefs.getPitch(context, languageCode)
        val rate = VoicePrefs.getRate(context, languageCode)

        tts?.setPitch(pitch)
        tts?.setSpeechRate(rate)
    }

    override fun stop() {
        tts?.stop()
        currentListener?.onDone()
    }

    override fun shutdown() {
        tts?.stop()
        tts?.shutdown()
        isReady = false
    }

    override fun isSpeaking(): Boolean = tts?.isSpeaking == true
}
