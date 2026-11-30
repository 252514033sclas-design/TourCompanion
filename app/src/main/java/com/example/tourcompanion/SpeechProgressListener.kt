package com.example.tourcompanion

interface SpeechProgressListener {
    fun onStart() {}
    fun onWordRange(start: Int, end: Int) {}
    fun onDone() {}
    fun onError(error: String?) {}
}
