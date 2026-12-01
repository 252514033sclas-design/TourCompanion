package com.example.tourcompanion

import android.content.Context
import android.content.ContextWrapper
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

class TanglishTravelFixETest {

    private lateinit var repository: AnswerRepository

    private class TestContext : ContextWrapper(null) {
        override fun getApplicationContext(): Context = this
    }

    @Before
    fun setUp() {
        val context = TestContext()
        QueryProcessor.clearSessionDestination()
        repository = AnswerRepository(
            context = context,
            local = QueryProcessor(context),
            remote = AiAnswerClient("")
        )
    }

    @Test
    fun test01_SmallTalkTanglishRegression() {
        val smallTalkList = listOf(
            "Saptingala",
            "Saapteengala",
            "Saaptiya",
            "Saaptiyacha",
            "Saapdacha"
        )

        for (query in smallTalkList) {
            val reply = SmallTalk.reply(query)
            assertNotNull("SmallTalk should reply for '$query'", reply)
        }
    }

    @Test
    fun test02_TanglishTransportQueries() {
        // Marina Beach ku eppadi poganum?
        val q1 = "Marina Beach ku eppadi poganum?"
        val intent1 = QueryProcessor.classifyTravelIntent(q1)
        assertEquals(TravelIntent.DISTANCE_DIRECTIONS, intent1.intent)
        assertEquals("Marina Beach", QueryProcessor.resolveDestination(q1)?.canonicalName)

        // Valluvar Kottam ku enna bus edukkanum?
        val q2 = "Valluvar Kottam ku enna bus edukkanum?"
        val t2 = QueryProcessor.detectTransportIntent(q2)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, t2.subIntent)

        // Phoenix Mall ku metro la pogalama?
        val q3 = "Phoenix Mall ku metro la pogalama?"
        val t3 = QueryProcessor.detectTransportIntent(q3)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, t3.subIntent)
    }

    @Test
    fun test03_TanglishNearbyQuery() {
        val q = "Marina Beach pakathula enna irukku?"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertTrue("Proximity query '$q' should require location", classification.requiresLocation)
    }

    @Test
    fun test04_ExistingEnglishRegression() {
        val q1 = "Which transport should I take to Marina Beach?"
        val t1 = QueryProcessor.detectTransportIntent(q1)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, t1.subIntent)

        val q2 = "Which bus should I take to Valluvar Kottam?"
        val t2 = QueryProcessor.detectTransportIntent(q2)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, t2.subIntent)

        val q3 = "How can I reach Vandalur Zoo?"
        val intent3 = QueryProcessor.classifyTravelIntent(q3)
        assertEquals(TravelIntent.DISTANCE_DIRECTIONS, intent3.intent)
    }

    @Test
    fun test05_EntityPreservationAndOutOfScopeTanglish() = runBlocking {
        // Poonamallee Bus Terminus
        val (_, dest1) = QueryProcessor.extractOriginDestination("From Central to Poonamallee Bus Terminus")
        assertEquals("Poonamallee Bus Terminus", dest1)

        // Vadapalani Bus Stop
        val (_, dest2) = QueryProcessor.extractOriginDestination("From Koyambedu to Vadapalani Bus Stop")
        assertEquals("Vadapalani Bus Stop", dest2)

        // Poonamallee to broad way
        val (orig3, dest3) = QueryProcessor.extractOriginDestination("From Poonamallee to broad way")
        assertEquals("Poonamallee", orig3)
        assertEquals("Broadway", dest3)

        // Out of scope Tanglish
        val ootyAns = repository.answer("Ooty ku poganum")
        assertTrue("Ooty query should return out of scope response",
            ootyAns.text.contains("don't have verified information about Ooty", ignoreCase = true) ||
            ootyAns.text.contains("verified", ignoreCase = true)
        )
    }
}
