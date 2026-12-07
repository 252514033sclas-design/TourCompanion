package com.example.tourcompanion

import android.content.Context
import android.content.ContextWrapper
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

class FollowUpAndCacheTest {

    private class TestContext : ContextWrapper(null) {
        override fun getApplicationContext(): Context = this
    }

    private lateinit var repo: AnswerRepository

    @Before
    fun setUp() {
        val context = TestContext()
        AnswerRepository.clearRouteContext()
        ChatViewModel.clearQueryCache()
        QueryProcessor.clearSessionDestination()
        repo = AnswerRepository(
            context = context,
            transport = TransportRepository(api = TransportApiClient("http://127.0.0.1/tourcompanion/api/")),
            remote = AiAnswerClient("http://127.0.0.1/tourcompanion/api/ask.php"),
            local = QueryProcessor(context)
        )
    }

    @Test
    fun testFareFollowUpUsesLastRouteContextAndLabelsApprox() = runBlocking {
        val routeAns = repo.answer("Bus from Chennai Central to Marina Beach")
        assertTrue(routeAns.text.contains("27D"))

        val fareAns = repo.answer("How much will it cost?")
        assertTrue("Expected Marina Beach in fare answer, got: ${fareAns.text}", fareAns.text.contains("Marina Beach"))
        assertTrue("Expected approx. label in fare answer, got: ${fareAns.text}", fareAns.text.contains("approx.", ignoreCase = true))
        assertTrue("Expected ₹ symbol in fare answer, got: ${fareAns.text}", fareAns.text.contains("₹"))
    }

    @Test
    fun testDurationFollowUpUsesLastRouteContextAndLabelsApprox() = runBlocking {
        repo.answer("Bus from T. Nagar to Guindy")

        val timeAns = repo.answer("how long will it take?")
        assertTrue("Expected Guindy in time answer, got: ${timeAns.text}", timeAns.text.contains("Guindy"))
        assertTrue("Expected approx. label in time answer, got: ${timeAns.text}", timeAns.text.contains("approx.", ignoreCase = true))
        assertTrue("Expected mins in time answer, got: ${timeAns.text}", timeAns.text.contains("min", ignoreCase = true))
    }

    @Test
    fun testReturnTripFollowUpReversesOriginAndDestination() = runBlocking {
        val outAns = repo.answer("Bus from Chennai Central to Marina Beach")
        assertTrue(outAns.text.contains("27D"))

        val retAns = repo.answer("return trip")
        assertTrue("Expected Bus 27D in return trip answer, got: ${retAns.text}", retAns.text.contains("27D"))
        assertTrue("Expected Chennai Central in return trip answer, got: ${retAns.text}", retAns.text.contains("Chennai Central"))
    }

    @Test
    fun testOfflineTransitGraphWarmUpAndRouteEquivalence() {
        OfflineTransitGraph.warmUp()

        val tnToGuindy = OfflineTransitGraph.findRoute("T. Nagar", "Guindy")
        assertNotNull(tnToGuindy)
        assertEquals("21G", tnToGuindy!!.legs.first().routeNumber)

        val centralToMarina = OfflineTransitGraph.findRoute("MGR Central", "Marina")
        assertNotNull(centralToMarina)
        assertEquals("27D", centralToMarina!!.legs.first().routeNumber)
    }

    @Test
    fun testClearQueryCacheAndRouteContextDoesNotThrow() {
        ChatViewModel.clearQueryCache()
        AnswerRepository.clearRouteContext()
        assertNull(AnswerRepository.lastRouteContext)
    }
}
