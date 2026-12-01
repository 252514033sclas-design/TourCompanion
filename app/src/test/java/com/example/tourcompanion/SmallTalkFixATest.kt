package com.example.tourcompanion

import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Test

class SmallTalkFixATest {

    @Test
    fun testPositiveAcknowledgments() {
        val acknowledgments = listOf(
            "Ok", "OK", "okay", "  okay  ", "Cool", "sure", "alright",
            "fine", "super", "nice", "got it", "done", "yes", "yeah",
            "yup", "seri", "sari", "ok semmozhi", "sure semmozhi"
        )

        for (ack in acknowledgments) {
            val reply = SmallTalk.reply(ack)
            assertNotNull("Expected SmallTalk reply for acknowledgment: '$ack'", reply)
        }
    }

    @Test
    fun testPositiveTanglishCourtesies() {
        val tanglish = listOf(
            "Saptingala", "saptingala?", "Saapteengala?", "saaptiya?",
            "saaptiyacha", "saapdacha", "Epdi irukinga?", "Epdi irukeenga?",
            "Eppadi irukinga?", "Nalla irukingala?", "Enna panreenga?"
        )

        for (phrase in tanglish) {
            val reply = SmallTalk.reply(phrase)
            assertNotNull("Expected SmallTalk reply for Tanglish phrase: '$phrase'", reply)
        }
    }

    @Test
    fun testNegativeTravelQueries() {
        val travelQueries = listOf(
            "Which bus should I take?",
            "How do I reach Marina Beach?",
            "What transport should I use?",
            "Tell me about Marina Beach",
            "What is near me?",
            "I want to go to Chennai Central",
            "Is there a nice hotel near Marina?",
            "I am sure how to reach Marina Beach"
        )

        for (query in travelQueries) {
            val reply = SmallTalk.reply(query)
            assertNull("Expected null (not small talk) for travel query: '$query'", reply)
        }
    }
}
