package com.example.tourcompanion

import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * Step 8 Unit Test Suite: GPS Origin -> Verified Transport Stop -> Route Engine.
 * Verifies Priority 1 (explicit origin), Priority 2 (fresh GPS origin with mocked coordinates),
 * Priority 3 (location unavailable), non-metro destinations, walking distance rules,
 * and regression preservation.
 */
class TransportGpsOriginRoutingTest {

    private val testBaseUrl = "http://localhost/tourcompanion/api/"
    private val apiClient = TransportApiClient(testBaseUrl)
    private val repository = TransportRepository(api = apiClient)

    @Before
    fun setUp() {
        if (QueryProcessor.aliasMatcher == null || QueryProcessor.aliasMatcher?.resolveDestination("Nexus Mall") == null) {
            val destApiClient = DestinationApiClient(testBaseUrl)
            val loadedAliases = runBlocking {
                val response = destApiClient.getDestinationAliases()
                if (response is DestinationApiClient.Response.Success) {
                    response.data
                } else {
                    emptyList()
                }
            }
            if (loadedAliases.isNotEmpty()) {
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
                    20 to "Our Lady of Light Church (Luz Church)",
                    24 to "DakshinaChitra Heritage Museum",
                    31 to "Semmozhi Poonga",
                    36 to "Arignar Anna Zoological Park / Vandalur Zoo",
                    50 to "Royapuram Railway Station",
                    51 to "VR Chennai",
                    52 to "Nexus Vijaya Mall",
                    53 to "Phoenix Marketcity Chennai",
                    54 to "Express Avenue",
                    55 to "Chennai Citi Centre",
                    56 to "Ampa Skywalk",
                    57 to "The Marina Mall",
                    58 to "Vivira Mall"
                )
                QueryProcessor.aliasMatcher = DestinationAliasMatcher.fromAliases(loadedAliases, canonicalMap)
            }
        }
    }

    @After
    fun tearDown() {
        // Leave matcher initialized or clean
    }

    // =========================================================================
    // Priority 1 — Explicit Origin (Zero GPS requested)
    // =========================================================================

    @Test
    fun testPriority1_ExplicitOrigin_PoonamalleeToNexusMall() = runBlocking {
        val query = "I am at Poonamallee. Which bus should I take to Nexus Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("Poonamallee", intent.origin)
        assertEquals("Nexus Vijaya Mall", intent.destination)
        assertEquals("bus", intent.mode)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = null,
            userLon = null
        )
        assertTrue("Answer must not be blank", answer.isNotBlank())
        assertTrue("Must suggest route or bus", answer.contains("Bus") || answer.contains("Take"))
        assertTrue("Must reference destination stop proximity", answer.contains("Nexus Vijaya Mall"))
        assertFalse("Must NOT contain 'Walk X m'", answer.contains(Regex("\\bwalk\\s+\\d+", RegexOption.IGNORE_CASE)))
    }

    @Test
    fun testPriority1_ExplicitOrigin_FromVadapalaniToMarinaBeach() = runBlocking {
        val query = "From Vadapalani, how can I travel to Marina Beach?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("Vadapalani", intent.origin)
        assertEquals("Marina Beach", intent.destination)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = null,
            userLon = null
        )
        assertTrue("Answer must not be blank", answer.isNotBlank())
        assertTrue("Must return verified routes", answer.contains("Bus") || answer.contains("routes from Vadapalani"))
        assertFalse("Must NOT contain 'Walk X m'", answer.contains(Regex("\\bwalk\\s+\\d+", RegexOption.IGNORE_CASE)))
    }

    @Test
    fun testPriority1_ExplicitOrigin_CentralToPhoenixMall() = runBlocking {
        val query = "I'm at Chennai Central. Which transport should I use to Phoenix Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("Chennai Central", intent.origin)
        assertEquals("Phoenix Marketcity Chennai", intent.destination)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = null,
            userLon = null
        )
        assertTrue("Answer must not be blank", answer.isNotBlank())
        assertFalse("Must NOT contain 'Walk X m'", answer.contains(Regex("\\bwalk\\s+\\d+", RegexOption.IGNORE_CASE)))
    }

    // =========================================================================
    // Priority 2 — Fresh GPS Origin
    // =========================================================================

    @Test
    fun testPriority2_GpsOrigin_NearCentralToNexusMall() = runBlocking {
        val query = "Which transport should I take to Nexus Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertNull("Origin must be null when not provided", intent.origin)
        assertEquals("Nexus Vijaya Mall", intent.destination)

        // Mock coordinates near Chennai Central (13.0827, 80.2707)
        val testLat = 13.0827
        val testLon = 80.2707

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = testLat,
            userLon = testLon
        )
        assertTrue("Answer must not be blank", answer.isNotBlank())
        assertTrue("Must state nearest verified stop to user", answer.contains("Your nearest verified"))
        assertTrue("Must state destination stop proximity", answer.contains("Nexus Vijaya Mall"))
        assertTrue("Must state straight-line approximate distance", answer.contains("approximately"))
        assertFalse("Must NOT contain 'Walk X m'", answer.contains(Regex("\\bwalk\\s+\\d+", RegexOption.IGNORE_CASE)))
    }

    @Test
    fun testPriority2_GpsOrigin_NearCentralToMarinaBeach() = runBlocking {
        val query = "I want to go to Marina Beach. Which transport should I use?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertNull(intent.origin)
        assertEquals("Marina Beach", intent.destination)

        // Mock coordinates near Central
        val testLat = 13.0827
        val testLon = 80.2707

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = testLat,
            userLon = testLon
        )
        assertTrue("Answer must not be blank", answer.isNotBlank())
        assertTrue("Must state nearest verified stop", answer.contains("Your nearest verified"))
        assertFalse("Must NOT contain 'Walk X m'", answer.contains(Regex("\\bwalk\\s+\\d+", RegexOption.IGNORE_CASE)))
    }

    // =========================================================================
    // Priority 3 — Location Unavailable (Denied, Timeout, Invalid Coordinates)
    // =========================================================================

    @Test
    fun testPriority3_LocationNull_ReturnsHonestMessage() = runBlocking {
        val query = "Which transport should I take to Nexus Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = null,
            userLon = null
        )
        assertEquals(QueryProcessor.TRANSPORT_LOCATION_REQUIRED_MESSAGE, answer)
        assertFalse("Must NOT invent route", answer.contains("Board Bus"))
        assertFalse("Must NOT invent route", answer.contains("Metro"))
    }

    @Test
    fun testPriority3_InvalidCoordinate_NullIsland_ReturnsHonestMessage() = runBlocking {
        val query = "Which transport should I take to Nexus Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = 0.0,
            userLon = 0.0
        )
        assertEquals(QueryProcessor.TRANSPORT_LOCATION_REQUIRED_MESSAGE, answer)
    }

    @Test
    fun testPriority3_InvalidCoordinate_NaN_ReturnsHonestMessage() = runBlocking {
        val query = "Which transport should I take to Nexus Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = Double.NaN,
            userLon = 80.2707
        )
        assertEquals(QueryProcessor.TRANSPORT_LOCATION_REQUIRED_MESSAGE, answer)
    }

    // =========================================================================
    // Non-Metro Destinations (The Marina Mall, Vivira Mall, Vandalur Zoo)
    // =========================================================================

    @Test
    fun testNonMetroDestination_TheMarinaMall_NoFakeMetro() = runBlocking {
        val query = "Which metro should I take to The Marina Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("The Marina Mall", intent.destination)
        assertEquals("subway", intent.mode)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = 13.0827,
            userLon = 80.2707
        )
        assertTrue("Must state no direct metro station near The Marina Mall", answer.contains("no direct metro station near The Marina Mall", ignoreCase = true))
        assertFalse("Must NOT mention bus stop in explicit metro query", answer.contains("bus stop", ignoreCase = true))
        assertFalse("Must NOT claim metro exists", answer.contains("Board Metro", ignoreCase = true))
    }

    @Test
    fun testNonMetroDestination_ViviraMall_NoFakeMetro() = runBlocking {
        val query = "Which metro should I take to Vivira Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("Vivira Mall", intent.destination)
        assertEquals("subway", intent.mode)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = 13.0827,
            userLon = 80.2707
        )
        assertTrue("Must state no direct metro station near Vivira Mall", answer.contains("no direct metro station near Vivira Mall", ignoreCase = true))
        assertFalse("Must NOT mention bus stop in explicit metro query", answer.contains("bus stop", ignoreCase = true))
    }

    @Test
    fun testNonMetroDestination_VandalurZoo_NoFakeMetro() = runBlocking {
        val query = "Which metro should I take to Vandalur Zoo?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertTrue(intent.destination?.contains("Vandalur") == true)
        assertEquals("subway", intent.mode)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = 13.0827,
            userLon = 80.2707
        )
        assertTrue("Must state no direct metro station near Vandalur Zoo", answer.contains("no direct metro station", ignoreCase = true))
    }

    // =========================================================================
    // Negative Regressions (Non-transport Queries must NOT be Transport)
    // =========================================================================

    @Test
    fun testNegativeRegressions_NexusMallQueries() {
        val q1 = "How far is Nexus Mall?"
        val r1 = QueryProcessor.classifyTravelIntent(q1)
        assertEquals(TravelIntent.DISTANCE_DIRECTIONS, r1.intent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent(q1).subIntent)

        val q2 = "Where is Nexus Mall?"
        val r2 = QueryProcessor.classifyTravelIntent(q2)
        assertFalse(r2.intent == TravelIntent.TRANSPORT_ROUTE_SEARCH)

        val q3 = "Tell me about Nexus Mall."
        val r3 = QueryProcessor.classifyTravelIntent(q3)
        assertEquals(TravelIntent.DESTINATION_DETAILS, r3.intent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent(q3).subIntent)

        val q4 = "What are the timings of Nexus Mall?"
        val r4 = QueryProcessor.classifyTravelIntent(q4)
        assertEquals(TravelIntent.DESTINATION_TIMING, r4.intent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent(q4).subIntent)
    }
}
