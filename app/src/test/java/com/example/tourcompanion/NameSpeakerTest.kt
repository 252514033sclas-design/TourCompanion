package com.example.tourcompanion

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class NameSpeakerTest {

    @Test
    fun `segment splits example sentence around Semmozhi`() {
        val text = "Vanakkam Akash! I'm Semmozhi, your travel buddy."
        val segments = NameSegmenter.segment(text, "en")

        assertEquals(3, segments.size)
        assertEquals(SpeechSegment.Text("Vanakkam Akash! I'm", 0, 19), segments[0])
        assertEquals(SpeechSegment.Name("Semmozhi", 20, 28), segments[1])
        assertEquals(SpeechSegment.Text(", your travel buddy.", 28, 48), segments[2])
    }

    @Test
    fun `segment handles multiple occurrences case-insensitively`() {
        val text = "Ask SEMMOZHI or செம்மொழி or सेम्मोझी!"
        val segments = NameSegmenter.segment(text, "en")

        assertEquals(7, segments.size)
        assertEquals(SpeechSegment.Text("Ask", 0, 3), segments[0])
        assertEquals(SpeechSegment.Name("SEMMOZHI", 4, 12), segments[1])
        assertEquals(SpeechSegment.Text("or", 13, 15), segments[2])
        assertEquals(SpeechSegment.Name("செம்மொழி", 16, 24), segments[3])
        assertEquals(SpeechSegment.Text("or", 25, 27), segments[4])
        assertEquals(SpeechSegment.Name("सेम्मोझी", 28, 36), segments[5])
        assertEquals(SpeechSegment.Text("!", 36, 37), segments[6])
    }

    @Test
    fun `segment handles name at start, end, and standalone`() {
        val onlyName = NameSegmenter.segment("Semmozhi", "en")
        assertEquals(listOf(SpeechSegment.Name("Semmozhi", 0, 8)), onlyName)

        val atStart = NameSegmenter.segment("Semmozhi helps you.", "en")
        assertEquals(2, atStart.size)
        assertTrue(atStart[0] is SpeechSegment.Name)
        assertEquals(SpeechSegment.Text("helps you.", 9, 19), atStart[1])

        val atEnd = NameSegmenter.segment("Ask Semmozhi", "en")
        assertEquals(2, atEnd.size)
        assertEquals(SpeechSegment.Text("Ask", 0, 3), atEnd[0])
        assertTrue(atEnd[1] is SpeechSegment.Name)
    }

    @Test
    fun `segment returns single text segment when name does not appear`() {
        val text = "Marina Beach is an iconic coastal landmark."
        val segments = NameSegmenter.segment(text, "en")

        assertEquals(listOf(SpeechSegment.Text(text, 0, text.length)), segments)
    }

    @Test
    fun `segment does not split when language is Tamil`() {
        val text = "வணக்கம்! நான் செம்மொழி, உங்கள் பயணத் தோழி."
        val segments = NameSegmenter.segment(text, "ta")
        assertEquals(listOf(SpeechSegment.Text(text, 0, text.length)), segments)

        val segmentsTaIn = NameSegmenter.segment(text, "ta-IN")
        assertEquals(listOf(SpeechSegment.Text(text, 0, text.length)), segmentsTaIn)
    }

    @Test
    fun `mapRangeToDisplay maps text and name segments to exact original offsets`() {
        val text = "Vanakkam Akash! I'm Semmozhi, your travel buddy."
        val segments = NameSegmenter.segment(text, "en")

        val first = segments[0] as SpeechSegment.Text
        val (s0, e0) = NameSegmenter.mapRangeToDisplay(first, 9, 14)
        assertEquals("Akash", text.substring(s0, e0))

        val nameSeg = segments[1] as SpeechSegment.Name
        val (sn, en) = NameSegmenter.mapRangeToDisplay(nameSeg, 0, 1)
        assertEquals("Semmozhi", text.substring(sn, en))

        val last = segments[2] as SpeechSegment.Text
        val (s2, e2) = NameSegmenter.mapRangeToDisplay(last, 7, 13)
        assertEquals("travel", text.substring(s2, e2))
    }

    @Test
    fun `source resolver respects priority recording then tamil tts then fallback`() {
        assertEquals(
            NameVoiceSource.RECORDING,
            NameSourceResolver.resolve(hasRecording = true, useTamilForName = true, hasTamilVoice = true)
        )
        assertEquals(
            NameVoiceSource.RECORDING,
            NameSourceResolver.resolve(hasRecording = true, useTamilForName = false, hasTamilVoice = false)
        )
        assertEquals(
            NameVoiceSource.TAMIL_TTS,
            NameSourceResolver.resolve(hasRecording = false, useTamilForName = true, hasTamilVoice = true)
        )
        assertEquals(
            NameVoiceSource.FALLBACK,
            NameSourceResolver.resolve(hasRecording = false, useTamilForName = false, hasTamilVoice = true)
        )
        assertEquals(
            NameVoiceSource.FALLBACK,
            NameSourceResolver.resolve(hasRecording = false, useTamilForName = true, hasTamilVoice = false)
        )
    }

    @Test
    fun `viseme timeline covers E M O E REST`() {
        val timeline = NameSourceResolver.buildNameVisemeTimeline(600L)
        assertEquals(
            listOf(
                SemmozhiAvatarView.Viseme.E,
                SemmozhiAvatarView.Viseme.M,
                SemmozhiAvatarView.Viseme.O,
                SemmozhiAvatarView.Viseme.E,
                SemmozhiAvatarView.Viseme.REST
            ),
            timeline.map { it.viseme }
        )
        assertEquals(0L, timeline.first().delayMs)
        assertEquals(600L, timeline.last().delayMs)
    }

    @Test
    fun `playback controller handles sequential advance and mid-name interruption`() {
        val controller = NamePlaybackController()
        val segments = NameSegmenter.segment("Hi Semmozhi friend", "en")
        val sid = controller.start(segments)

        assertTrue(controller.isSpeaking)
        assertTrue(controller.currentSegment(sid) is SpeechSegment.Text)

        val second = controller.advance(sid)
        assertTrue(second is SpeechSegment.Name)

        // Interrupt mid-NAME
        val newSid = controller.interrupt()
        assertFalse(controller.isSpeaking)
        assertTrue(newSid > sid)
        assertNull(controller.currentSegment(sid))
        assertNull(controller.advance(sid))
    }
}
