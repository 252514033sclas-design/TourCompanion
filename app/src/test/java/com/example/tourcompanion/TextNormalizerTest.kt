package com.example.tourcompanion

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class TextNormalizerTest {

    @Test
    fun testNameRespelling() {
        val normEn = TextNormalizer.normalize("Hello Semmozhi, how are you?", "en", "Sem-moh-zhee")
        assertTrue(normEn.spokenText.contains("Sem-moh-zhee"))

        val normTa = TextNormalizer.normalize("வணக்கம் Semmozhi!", "ta")
        assertTrue(normTa.spokenText.contains("செம்மொழி"))

        val normHi = TextNormalizer.normalize("नमस्ते Semmozhi!", "hi")
        assertTrue(normHi.spokenText.contains("सेम्मोझी"))
    }

    @Test
    fun testCommonTermsExpansion() {
        val input = "Take MTC bus to T. Nagar or CMRL metro. Call 112 if emergency. Ticket ₹50 at 9:30 AM for 5km."
        val norm = TextNormalizer.normalize(input, "en")

        assertTrue(norm.spokenText.contains("M T C"))
        assertTrue(norm.spokenText.contains("C M R L"))
        assertTrue(norm.spokenText.contains("one one two"))
        assertTrue(norm.spokenText.contains("50 rupees"))
        assertTrue(norm.spokenText.contains("5 kilometers"))
        assertTrue(norm.spokenText.contains("9 30 AM"))
    }

    @Test
    fun testEmojiAndMarkdownStripping() {
        val input = "👋 Welcome to **Chennai**! #1 *Tourist* spot 😊."
        val norm = TextNormalizer.normalize(input, "en")

        assertFalse(norm.spokenText.contains("👋"))
        assertFalse(norm.spokenText.contains("😊"))
        assertFalse(norm.spokenText.contains("*"))
        assertFalse(norm.spokenText.contains("#"))
    }

    @Test
    fun testOffsetMapSizeMatchesOriginalWords() {
        val input = "Is the tap water safe?"
        val norm = TextNormalizer.normalize(input, "en")

        val origWords = input.split(" ")
        assertEquals(origWords.size, norm.wordOffsetMap.size)
    }
}
