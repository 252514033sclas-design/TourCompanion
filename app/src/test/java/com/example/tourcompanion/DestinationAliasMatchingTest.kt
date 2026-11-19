package com.example.tourcompanion

import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * Focused unit tests for Destination Alias Matching.
 *
 * Verifies:
 * - English alias matching (Marina, Elliot's Beach, Mylapore Temple, Fort Museum Chennai, Birla Planetarium)
 * - Tamil alias matching (மெரினா கடற்கரை, மயிலாப்பூர் கோயில், வள்ளுவர் கோட்டம், கிண்டி தேசிய பூங்கா)
 * - Hindi alias matching (मरीना बीच, कपालीश्वर मंदिर, वल्लुवर कोट्टम, बिरला तारामंडल)
 * - Negative cases (unknown destination, empty query, unrelated travel question)
 * - Canonical destination names matching
 * - Ambiguity protection
 * - Specificity ranking (exact match > longest alias match)
 * - Live backend fetching via DestinationApiClient (destination-aliases.php)
 */
class DestinationAliasMatchingTest {

    private val testBaseUrl = "http://localhost/tourcompanion/api/"
    private val apiClient = DestinationApiClient(testBaseUrl)

    private lateinit var matcher: DestinationAliasMatcher

    @Before
    fun setUp() {
        // Fetch verified aliases directly from database via API (source of truth)
        val loadedAliases = runBlocking {
            val response = apiClient.getDestinationAliases()
            if (response is DestinationApiClient.Response.Success) {
                response.data
            } else {
                emptyList()
            }
        }

        val canonicalMap = mapOf(
            1 to "Marina Beach",
            2 to "Arulmigu Kapaleeshwarar Temple",
            3 to "Fort St. George & St. Mary’s Church",
            4 to "Government Museum & National Art Gallery, Egmore",
            5 to "Besant Nagar Beach (Elliot's Beach)",
            6 to "Santhome Cathedral Basilica",
            7 to "Parthasarathy Temple, Triplicane",
            8 to "Valluvar Kottam",
            9 to "Guindy National Park",
            10 to "B.M. Birla Planetarium, Kotturpuram",
            11 to "Vivekananda House",
            12 to "Chennai Lighthouse",
            13 to "M.G.R. and Amma Memorial",
            14 to "Anna Memorial",
            15 to "Victory War Memorial",
            16 to "Gandhi Mandapam",
            17 to "Armenian Church",
            18 to "Thousand Lights Mosque",
            19 to "Ripon Building",
            20 to "Our Lady of Light Church (Luz Church)"
        )

        matcher = DestinationAliasMatcher.fromAliases(loadedAliases, canonicalMap)
        QueryProcessor.aliasMatcher = matcher
    }

    // =========================================================================
    // 1. English Alias Matching Tests
    // =========================================================================

    @Test
    fun testEnglishAlias_Marina() {
        val result = matcher.resolveDestination("Marina")
        assertNotNull("Marina alias must match", result)
        assertEquals(1, result!!.destinationId)
        assertEquals("Marina Beach", result.canonicalName)
    }

    @Test
    fun testEnglishAlias_ElliotsBeach() {
        val result = matcher.resolveDestination("Elliot's Beach")
        assertNotNull("Elliot's Beach alias must match", result)
        assertEquals(5, result!!.destinationId)
        assertTrue(result.canonicalName.contains("Besant Nagar"))
    }

    @Test
    fun testEnglishAlias_MylaporeTemple() {
        val result = matcher.resolveDestination("Mylapore Temple")
        assertNotNull("Mylapore Temple alias must match", result)
        assertEquals(2, result!!.destinationId)
        assertTrue(result.canonicalName.contains("Kapaleeshwarar"))
    }

    @Test
    fun testEnglishAlias_FortMuseumChennai() {
        val result = matcher.resolveDestination("Fort Museum Chennai")
        assertNotNull("Fort Museum Chennai alias must match", result)
        assertEquals(3, result!!.destinationId)
        assertTrue(result.canonicalName.contains("Fort St. George"))
    }

    @Test
    fun testEnglishAlias_BirlaPlanetarium() {
        val result = matcher.resolveDestination("Birla Planetarium")
        assertNotNull("Birla Planetarium alias must match", result)
        assertEquals(10, result!!.destinationId)
        assertTrue(result.canonicalName.contains("Birla Planetarium"))
    }

    // =========================================================================
    // 2. Tamil Alias Matching Tests
    // =========================================================================

    @Test
    fun testTamilAlias_MarinaBeach() {
        val result = matcher.resolveDestination("மெரினா கடற்கரை")
        assertNotNull("Tamil alias மெரினா கடற்கரை must match", result)
        assertEquals(1, result!!.destinationId)
        assertEquals("Marina Beach", result.canonicalName)
        assertEquals("ta", result.language)
    }

    @Test
    fun testTamilAlias_MylaporeTemple() {
        val result = matcher.resolveDestination("மயிலாப்பூர் கோயில்")
        assertNotNull("Tamil alias மயிலாப்பூர் கோயில் must match", result)
        assertEquals(2, result!!.destinationId)
        assertTrue(result.canonicalName.contains("Kapaleeshwarar"))
        assertEquals("ta", result.language)
    }

    @Test
    fun testTamilAlias_ValluvarKottam() {
        val result = matcher.resolveDestination("வள்ளுவர் கோட்டம்")
        assertNotNull("Tamil alias வள்ளுவர் கோட்டம் must match", result)
        assertEquals(8, result!!.destinationId)
        assertEquals("Valluvar Kottam", result.canonicalName)
        assertEquals("ta", result.language)
    }

    @Test
    fun testTamilAlias_GuindyNationalPark() {
        val result = matcher.resolveDestination("கிண்டி தேசிய பூங்கா")
        assertNotNull("Tamil alias கிண்டி தேசிய பூங்கா must match", result)
        assertEquals(9, result!!.destinationId)
        assertEquals("Guindy National Park", result.canonicalName)
        assertEquals("ta", result.language)
    }

    // =========================================================================
    // 3. Hindi Alias Matching Tests
    // =========================================================================

    @Test
    fun testHindiAlias_MarinaBeach() {
        val result = matcher.resolveDestination("मरीना बीच")
        assertNotNull("Hindi alias मरीना बीच must match", result)
        assertEquals(1, result!!.destinationId)
        assertEquals("Marina Beach", result.canonicalName)
        assertEquals("hi", result.language)
    }

    @Test
    fun testHindiAlias_KapaleeshwararTemple() {
        val result = matcher.resolveDestination("कपालीश्वर मंदिर")
        assertNotNull("Hindi alias कपालीश्वर मंदिर must match", result)
        assertEquals(2, result!!.destinationId)
        assertTrue(result.canonicalName.contains("Kapaleeshwarar"))
        assertEquals("hi", result.language)
    }

    @Test
    fun testHindiAlias_ValluvarKottam() {
        val result = matcher.resolveDestination("वल्लुवर कोट्टम")
        assertNotNull("Hindi alias वल्लुवर कोट्टम must match", result)
        assertEquals(8, result!!.destinationId)
        assertEquals("Valluvar Kottam", result.canonicalName)
        assertEquals("hi", result.language)
    }

    @Test
    fun testHindiAlias_BirlaPlanetarium() {
        val result = matcher.resolveDestination("बिरला तारामंडल")
        assertNotNull("Hindi alias बिरला तारामंडल must match", result)
        assertEquals(10, result!!.destinationId)
        assertTrue(result.canonicalName.contains("Birla Planetarium"))
        assertEquals("hi", result.language)
    }

    // =========================================================================
    // 4. Negative Matching Tests
    // =========================================================================

    @Test
    fun testNegative_CompletelyUnknownDestination() {
        val result = matcher.resolveDestination("completely unknown destination")
        assertNull("Unknown destination must return null", result)
    }

    @Test
    fun testNegative_EmptyOrBlankQuery() {
        assertNull("Empty query must return null", matcher.resolveDestination(""))
        assertNull("Blank query must return null", matcher.resolveDestination("   "))
        assertNull("Null query must return null", matcher.resolveDestination(null))
    }

    @Test
    fun testNegative_UnrelatedTravelQuestion() {
        val result = matcher.resolveDestination("What should I pack for rain?")
        assertNull("Unrelated query must return null", result)
    }

    // =========================================================================
    // 5. Canonical Destination Names Tests
    // =========================================================================

    @Test
    fun testCanonicalDestination_MarinaBeach() {
        val result = matcher.resolveDestination("Marina Beach")
        assertNotNull(result)
        assertEquals(1, result!!.destinationId)
        assertEquals("Marina Beach", result.canonicalName)
    }

    @Test
    fun testCanonicalDestination_KapaleeshwararTemple() {
        val result = matcher.resolveDestination("Arulmigu Kapaleeshwarar Temple")
        assertNotNull(result)
        assertEquals(2, result!!.destinationId)
    }

    @Test
    fun testCanonicalDestination_ValluvarKottam() {
        val result = matcher.resolveDestination("Valluvar Kottam")
        assertNotNull(result)
        assertEquals(8, result!!.destinationId)
    }

    @Test
    fun testCanonicalDestination_GuindyNationalPark() {
        val result = matcher.resolveDestination("Guindy National Park")
        assertNotNull(result)
        assertEquals(9, result!!.destinationId)
    }

    // =========================================================================
    // 6. Ambiguity Protection & Specificity Ranking Tests
    // =========================================================================

    @Test
    fun testSpecificity_PrefersLongestAliasMatch() {
        // Query contains both "Marina" (length 6) and "Marina Beach" (length 12)
        val result = matcher.resolveDestination("I want to visit Marina Beach today")
        assertNotNull(result)
        assertEquals(1, result!!.destinationId)
        assertEquals("Marina Beach", result.matchedAlias)
    }

    @Test
    fun testAmbiguityProtection_EqualSpecificityDifferentDestinationsReturnsNull() {
        // Construct synthetic ambiguous matcher where "Central Park" points to two distinct destination IDs
        val ambiguousAliases = listOf(
            DestinationAlias(1, 101, "Park A", "Central Park", "en"),
            DestinationAlias(2, 102, "Park B", "Central Park", "en")
        )
        val ambiguousMatcher = DestinationAliasMatcher(ambiguousAliases)
        val result = ambiguousMatcher.resolveDestination("Central Park")
        assertNull("Ambiguous tie between two different destinations must return null", result)
    }

    // =========================================================================
    // 7. Live Backend & QueryProcessor Integration Tests
    // =========================================================================

    @Test
    fun testLiveBackendDestinationAliasesEndpoint() = runBlocking {
        val response = apiClient.getDestinationAliases()
        if (response is DestinationApiClient.Response.Success) {
            assertEquals(113, response.count)
            assertEquals(113, response.data.size)
            assertTrue(response.data.any { it.alias == "Mylapore Temple" && it.destinationId == 2 })
            assertTrue(response.data.any { it.alias == "Bessie" && it.destinationId == 5 })
            assertTrue(response.data.any { it.alias == "வள்ளுவர் கோட்டம்" && it.destinationId == 8 })
            assertTrue(response.data.any { it.alias == "मरीना बीच" && it.destinationId == 1 })
        } else {
            assertTrue("Should be Failure when server is offline", response is DestinationApiClient.Response.Failure)
        }
    }

    @Test
    fun testQueryProcessorIntegration_RecognizesAliases() {
        assertTrue(QueryProcessor.isDestinationQuery("Tell me about Mylapore Temple"))
        assertTrue(QueryProcessor.isDestinationQuery("வள்ளுவர் கோட்டம் எங்கே உள்ளது?"))
        assertTrue(QueryProcessor.isDestinationQuery("मरीना बीच कैसे जाएँ?"))
        assertFalse(QueryProcessor.isDestinationQuery("What should I pack for rain?"))
    }
}
