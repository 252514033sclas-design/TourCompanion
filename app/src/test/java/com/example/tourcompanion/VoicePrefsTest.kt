package com.example.tourcompanion

import org.junit.Assert.assertEquals
import org.junit.Test

class VoicePrefsTest {

    @Test
    fun testDefaultRespellingPerLanguage() {
        fun defaultRespelling(lang: String): String = when (lang) {
            "ta" -> "செம்மொழி"
            "hi" -> "सेम्मोझी"
            else -> "Sem-moh-zhee"
        }

        assertEquals("Sem-moh-zhee", defaultRespelling("en"))
        assertEquals("செம்மொழி", defaultRespelling("ta"))
        assertEquals("सेम्मोझी", defaultRespelling("hi"))
    }
}
