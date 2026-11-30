package com.example.tourcompanion

import android.content.Context

object TtsManager {

    @Volatile
    private var engineInstance: TtsEngine? = null

    fun getEngine(context: Context): TtsEngine =
        engineInstance ?: synchronized(this) {
            engineInstance ?: AndroidTtsEngine(context.applicationContext).also {
                engineInstance = it
                it.init {}
            }
        }

    fun speak(
        context: Context,
        text: String,
        languageCode: String = "en",
        utteranceId: String = "semmozhi_utt",
        listener: SpeechProgressListener = object : SpeechProgressListener {}
    ) {
        val engine = getEngine(context)
        engine.speak(text, languageCode, utteranceId, listener)
    }

    fun stop(context: Context) {
        engineInstance?.stop()
    }

    fun shutdown() {
        engineInstance?.shutdown()
        engineInstance = null
    }

    fun isSpeaking(context: Context): Boolean =
        engineInstance?.isSpeaking() == true
}
