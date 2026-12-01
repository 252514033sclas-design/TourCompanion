package com.example.tourcompanion

import android.content.Context
import android.content.ContextWrapper
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

class NearbyLocationFixFTest {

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

    // ==========================================================
    // 1. GPS-origin nearby queries
    // ==========================================================

    @Test
    fun test01_whatIsNearMe_GpsOrigin() {
        val q = "What is near me?"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertEquals(TravelIntent.NEARBY_ATTRACTIONS, classification.intent)
        assertTrue("User-location query 'What is near me?' MUST require location", classification.requiresLocation)
    }

    @Test
    fun test02_whatMallIsNearMe_CategoryFilter() {
        val q = "What mall is near me?"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertEquals(TravelIntent.NEARBY_ATTRACTIONS, classification.intent)
        assertTrue(classification.requiresLocation)

        val cat = QueryProcessor.extractCategoryFilter(q)
        assertEquals("Shopping Mall", cat)
    }

    @Test
    fun test03_whatTemplesAreNearMe_CategoryFilter() {
        val q = "What temples are near me?"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertEquals(TravelIntent.NEARBY_ATTRACTIONS, classification.intent)
        assertTrue(classification.requiresLocation)

        val cat = QueryProcessor.extractCategoryFilter(q)
        assertEquals("Temple", cat)
    }

    @Test
    fun test04_whichMetroIsNearMe_TransportNearby() {
        val q = "Which metro is near me?"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertEquals(TravelIntent.TRANSPORT_NEARBY, classification.intent)
        assertTrue(classification.requiresLocation)
        assertEquals("subway", classification.transportIntent?.mode)
    }

    // ==========================================================
    // 2. Named-origin nearby queries (Landmark Origin)
    // ==========================================================

    @Test
    fun test05_whatIsNearMarinaBeach_LandmarkOrigin_DoesNotRequireGps() {
        val q = "What is near Marina Beach?"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertEquals(TravelIntent.NEARBY_ATTRACTIONS, classification.intent)
        assertFalse("Named landmark query 'What is near Marina Beach?' must NOT require phone GPS", classification.requiresLocation)

        val target = QueryProcessor.extractCandidateTarget(q)
        assertEquals("Marina Beach", target)
        assertEquals("Marina Beach", QueryProcessor.resolveDestination(target!!)?.canonicalName)
    }

    @Test
    fun test06_whatMallsAreNearMarinaBeach_LandmarkOriginAndCategory() {
        val q = "What malls are near Marina Beach?"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertEquals(TravelIntent.NEARBY_ATTRACTIONS, classification.intent)
        assertFalse("Named landmark query 'What malls are near Marina Beach?' must NOT require phone GPS", classification.requiresLocation)

        val target = QueryProcessor.extractCandidateTarget(q)
        assertEquals("Marina Beach", target)
        assertEquals("Shopping Mall", QueryProcessor.extractCategoryFilter(q))
    }

    @Test
    fun test07_whatIsNearValluvarKottam_LandmarkOrigin() {
        val q = "What is near Valluvar Kottam?"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertEquals(TravelIntent.NEARBY_ATTRACTIONS, classification.intent)
        assertFalse(classification.requiresLocation)

        val target = QueryProcessor.extractCandidateTarget(q)
        assertEquals("Valluvar Kottam", target)
    }

    @Test
    fun test08_marinaBeachPakathulaEnnaIrukku_TanglishLandmarkProximity() {
        val q = "Marina Beach pakathula enna irukku?"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertEquals(TravelIntent.NEARBY_ATTRACTIONS, classification.intent)
        assertFalse("Tanglish landmark query 'Marina Beach pakathula...' must NOT require phone GPS", classification.requiresLocation)

        val target = QueryProcessor.extractCandidateTarget(q)
        assertEquals("Marina Beach", target)
    }

    // ==========================================================
    // 3. Regressions & Intent Priority
    // ==========================================================

    @Test
    fun test09_whichTransportShouldITakeToMarinaBeach_TransportSearch() {
        val q = "Which transport should I take to Marina Beach?"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, classification.intent)
    }

    @Test
    fun test10_howFarIsMarinaBeach_DistanceDirections() {
        val q = "How far is Marina Beach?"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertEquals(TravelIntent.DISTANCE_DIRECTIONS, classification.intent)
    }

    @Test
    fun test11_tellMeAboutMarinaBeach_DestinationDetails() {
        val q = "Tell me about Marina Beach"
        val classification = QueryProcessor.classifyTravelIntent(q)
        assertEquals(TravelIntent.DESTINATION_DETAILS, classification.intent)
    }

    @Test
    fun test12_ootyKuPoganum_OutOfScope() = runBlocking {
        val answer = repository.answer("Ooty ku poganum")
        assertTrue("Out of scope Ooty query must return clear out-of-scope guidance",
            answer.text.contains("verified information about Ooty", ignoreCase = true) ||
            answer.text.contains("verified", ignoreCase = true)
        )
    }

    @Test
    fun test13_poonamalleeToBroadway_FixCPreserved() {
        val (orig, dest) = QueryProcessor.extractOriginDestination("Poonamallee to broad way")
        assertEquals("Poonamallee", orig)
        assertEquals("Broadway", dest)
    }

    @Test
    fun test14_saptingala_FixAPreserved() {
        val reply = SmallTalk.reply("Saptingala")
        assertNotNull("SmallTalk reply for 'Saptingala' must be preserved", reply)
    }

    // ==========================================================
    // 4. Critical GPS Independence Assertion
    // ==========================================================

    @Test
    fun test15_landmarkCoordinatesUsedWithoutPhoneGps() {
        val q = "What is near Marina Beach?"
        val candidate = QueryProcessor.extractCandidateTarget(q)
        assertNotNull(candidate)

        val resolved = QueryProcessor.resolveDestination(candidate!!)
        assertNotNull(resolved)
        assertEquals("Marina Beach", resolved?.canonicalName)

        val coords = QueryProcessor.getDestinationCoordinates(resolved!!.canonicalName)
        assertNotNull("Coordinates for Marina Beach must be non-null", coords)
        assertEquals(13.0499, coords!!.first, 0.001)
        assertEquals(80.2824, coords.second, 0.001)
    }
}
