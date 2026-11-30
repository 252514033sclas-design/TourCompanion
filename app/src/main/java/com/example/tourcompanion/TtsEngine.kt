package com.example.tourcompanion

interface TtsEngine {
    fun init(onReady: (Boolean) -> Unit)
    fun speak(text: String, languageCode: String, utteranceId: String, listener: SpeechProgressListener)
    fun stop()
    fun shutdown()
    fun isSpeaking(): Boolean
    val engineName: String
}
