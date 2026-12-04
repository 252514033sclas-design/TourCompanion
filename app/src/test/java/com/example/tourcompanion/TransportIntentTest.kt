package com.example.tourcompanion

import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * Focused unit tests for Transport Intent Detection, Sub-intents,
 * Transport Answer Construction, and Non-transport Regressions.
 */
class TransportIntentTest {

    @Before
    fun setUp() {
        if (QueryProcessor.aliasMatcher == null || QueryProcessor.aliasMatcher?.resolveDestination("Nexus Mall") == null) {
            val apiClient = DestinationApiClient(testBaseUrl)
            val loadedAliases = runBlocking {
                val response = apiClient.getDestinationAliases()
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

    // =========================================================================
    // 1. Transport Intent & Sub-intent Classification Tests
    // =========================================================================

    @Test
    fun testNearestBusStopIntent() {
        val intent = QueryProcessor.detectTransportIntent("Where is the nearest bus stop?")
        assertEquals(TransportSubIntent.TRANSPORT_NEARBY, intent.subIntent)
        assertEquals("bus", intent.mode)
    }

    @Test
    fun testMetroNearMeIntent() {
        val intent = QueryProcessor.detectTransportIntent("Metro near me")
        assertEquals(TransportSubIntent.TRANSPORT_NEARBY, intent.subIntent)
        assertEquals("subway", intent.mode)
    }

    @Test
    fun testWhatIsRoute5CIntent() {
        val intent = QueryProcessor.detectTransportIntent("What is route 5C?")
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("5C", intent.target)
    }

    @Test
    fun testTellMeAbout21GIntent() {
        val intent = QueryProcessor.detectTransportIntent("Tell me about 21G")
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("21G", intent.target)
    }

    @Test
    fun testBlueLineMetroIntent() {
        val intent = QueryProcessor.detectTransportIntent("Blue Line metro")
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("Blue", intent.target)
        assertEquals("subway", intent.mode)
    }

    @Test
    fun testWhatBusesStopAtBroadwayIntent() {
        val intent = QueryProcessor.detectTransportIntent("What buses stop at Broadway?")
        assertEquals(TransportSubIntent.TRANSPORT_STOP_ROUTE_LOOKUP, intent.subIntent)
        assertEquals("Broadway", intent.target)
    }

    @Test
    fun testWhichRoutesServeStopIntent() {
        val intent = QueryProcessor.detectTransportIntent("Which routes serve MTC-840?")
        assertEquals(TransportSubIntent.TRANSPORT_STOP_ROUTE_LOOKUP, intent.subIntent)
        assertEquals("MTC-840", intent.target)
    }

    @Test
    fun testAdditionalNearbyVariants() {
        assertEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("Bus stop near me").subIntent)
        assertEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("How do I find a bus?").subIntent)
        assertEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("Where can I catch a bus near Central?").subIntent)
        assertEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("Show buses near me").subIntent)
        assertEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("What buses are available near Marina?").subIntent)
        assertEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("Is there a metro near me?").subIntent)
        assertEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("Where is the nearest metro?").subIntent)
    }

    @Test
    fun testAdditionalRouteVariants() {
        val blue = QueryProcessor.detectTransportIntent("Tell me about the Blue Line")
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, blue.subIntent)
        assertEquals("Blue", blue.target)

        val green = QueryProcessor.detectTransportIntent("Green Line")
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, green.subIntent)
        assertEquals("Green", green.target)

        val route5C = QueryProcessor.detectTransportIntent("Tell me about 5C")
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, route5C.subIntent)
        assertEquals("5C", route5C.target)

        val route21G = QueryProcessor.detectTransportIntent("What is route 21G?")
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, route21G.subIntent)
        assertEquals("21G", route21G.target)
    }

    // =========================================================================
    // 2. Non-Transport & Regression Intent Tests
    // =========================================================================

    @Test
    fun testDestinationQuestionsAreNotTransport() {
        val marina = QueryProcessor.detectTransportIntent("Tell me about Marina Beach")
        assertEquals(TransportSubIntent.NONE, marina.subIntent)

        val kapaleeshwarar = QueryProcessor.detectTransportIntent("Arulmigu Kapaleeshwarar Temple timings")
        assertEquals(TransportSubIntent.NONE, kapaleeshwarar.subIntent)

        val reach = QueryProcessor.detectTransportIntent("How do I reach Marina?")
        assertEquals(TransportSubIntent.NONE, reach.subIntent)

        val history = QueryProcessor.detectTransportIntent("What is the history of Central?")
        assertEquals(TransportSubIntent.NONE, history.subIntent)

        val chennai = QueryProcessor.detectTransportIntent("What can I do in Chennai?")
        assertEquals(TransportSubIntent.NONE, chennai.subIntent)
    }

    @Test
    fun testSafetyQuestionsAreNotTransport() {
        val safeAtNight = QueryProcessor.detectTransportIntent("Is Marina safe at night?")
        assertEquals(TransportSubIntent.NONE, safeAtNight.subIntent)

        val atm = QueryProcessor.detectTransportIntent("ATM safety tips")
        assertEquals(TransportSubIntent.NONE, atm.subIntent)
    }

    @Test
    fun testEmergencyAndDistressNeverClassifiedAsTransport() {
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent("SOS").subIntent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent("help").subIntent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent("Call 112").subIntent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent("Someone is following me near the bus stop").subIntent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent("I was robbed on the bus").subIntent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent("Accident! Injured on road").subIntent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent("காப்பாற்றுங்கள்").subIntent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent("मदद बचाओ").subIntent)
    }

    @Test
    fun testSmallTalkAndEmptyQueryNotTransport() {
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent("").subIntent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent("   ").subIntent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent("hi").subIntent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent("hello").subIntent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent("who are you").subIntent)
    }

    // =========================================================================
    // 3. Transport Answer Formatting & Execution Tests
    // =========================================================================

    private val testBaseUrl = "http://localhost/tourcompanion/api/"
    private val transportRepo = TransportRepository(api = TransportApiClient(testBaseUrl))

    @Test
    fun testStopToRouteLimitationAnswer() = runBlocking {
        val intent = QueryProcessor.detectTransportIntent("What buses stop at Broadway?")
        val answer = QueryProcessor.processTransportQuery(intent, transportRepo)

        assertTrue(answer.contains("Based on the available Chennai transport data"))
        assertTrue(answer.contains("route-to-stop mapping"))
        assertTrue(answer.contains("not available in the current static dataset"))
        // Confirms it never guesses or claims specific routes
        assertFalse(answer.contains("The next bus is"))
    }

    @Test
    fun testNearbyStopsWithoutCoordinatesRequiresLocation() = runBlocking {
        val intent = QueryProcessor.detectTransportIntent("Where is the nearest bus stop?")
        val answer = QueryProcessor.processTransportQuery(intent, transportRepo, userLat = null, userLon = null)

        assertTrue(answer.contains("Based on the available Chennai transport data"))
        assertTrue(answer.contains("need your location coordinates"))
    }

    @Test
    fun testNearbyStopsWithCoordinatesReturnsFormattedStops() = runBlocking {
        val intent = QueryProcessor.detectTransportIntent("Where is the nearest bus stop?")
        // Central coordinates
        val answer = QueryProcessor.processTransportQuery(intent, transportRepo, userLat = 13.0814, userLon = 80.2729)

        assertTrue(answer.contains("Based on the available Chennai transport data"))
        assertTrue(answer.contains("nearby transport stops include:"))
        assertTrue(answer.contains("km away"))
        assertTrue(answer.contains("Distances are calculated straight-line estimates"))
        // Confirms no live tracking claims
        assertFalse(answer.contains("The next bus is"))
        assertFalse(answer.contains("will arrive in"))
    }

    @Test
    fun testRouteSearch5CAnswerFormatting() = runBlocking {
        val intent = QueryProcessor.detectTransportIntent("What is route 5C?")
        val answer = QueryProcessor.processTransportQuery(intent, transportRepo)

        assertTrue(answer.contains("Based on the available Chennai transport data"))
        assertTrue(answer.contains("matching routes for '5C':"))
        assertTrue(answer.contains("Route 5C:"))
        assertTrue(answer.contains("Bus"))
        assertTrue(answer.contains("Showing 5 of"))
        // Confirms no live claims
        assertFalse(answer.contains("approaching"))
        assertFalse(answer.contains("live travel"))
    }

    @Test
    fun testRouteSearchBlueLineAnswerFormatting() = runBlocking {
        val intent = QueryProcessor.detectTransportIntent("Tell me about the Blue Line")
        val answer = QueryProcessor.processTransportQuery(intent, transportRepo)

        assertTrue(answer.contains("Based on the available Chennai transport data"))
        assertTrue(answer.contains("matching routes for 'Blue':"))
        assertTrue(answer.contains("Metro"))
        assertTrue(answer.contains("Chennai Metro Rail Limited"))
    }

    @Test
    fun testRouteSearchNonExistentAnswerFormatting() = runBlocking {
        val intent = TransportIntent(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, target = "NONEXISTENT_9999")
        val answer = QueryProcessor.processTransportQuery(intent, transportRepo)

        assertTrue(answer.contains("Based on the available Chennai transport data"))
        assertTrue(answer.contains("no routes matching 'NONEXISTENT_9999' were found"))
    }

    @Test
    fun testOfflineTransportHandling() = runBlocking {
        val unreachableRepo = TransportRepository(api = TransportApiClient("http://127.0.0.1:59999/api/"))
        val intent = TransportIntent(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, target = "5C")
        val answer = QueryProcessor.processTransportQuery(intent, unreachableRepo)

        assertTrue(answer.contains("I can't access the transport database right now"))
    }

    // =========================================================================
    // Priority 4: Transport question parsing runtime verification
    // =========================================================================

    @Test
    fun testPriority4_Runtime_WhichBusShouldITakeFromTriplicaneToMarinaBeach() = runBlocking {
        val query = "Which bus should I take from Triplicane to Marina Beach?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertNull("English word 'should' must not be route target", intent.target)
        assertEquals("Triplicane", intent.origin)
        assertEquals("Marina Beach", intent.destination)

        val answer = QueryProcessor.processTransportQuery(intent, transportRepo)
        assertFalse("Answer must not search for 'should'", answer.contains("'should'"))
        assertTrue("Answer must mention Triplicane", answer.contains("Triplicane"))
        assertTrue("Answer must return verified MTC routes", answer.contains("Route 13") || answer.contains("Route 27B"))
    }

    @Test
    fun testPriority4_Runtime_WhichBusGoesFromTriplicaneToMarinaBeach() = runBlocking {
        val query = "Which bus goes from Triplicane to Marina Beach?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertNull(intent.target)
        assertEquals("Triplicane", intent.origin)
        assertEquals("Marina Beach", intent.destination)

        val answer = QueryProcessor.processTransportQuery(intent, transportRepo)
        assertTrue("Answer must mention Triplicane", answer.contains("Triplicane"))
        assertTrue("Answer must return verified MTC routes", answer.contains("Route 13") || answer.contains("Route 27B"))
    }

    @Test
    fun testPriority4_Runtime_WhichBusIs21G() = runBlocking {
        val query = "Which bus is 21G?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("21G", intent.target)

        val answer = QueryProcessor.processTransportQuery(intent, transportRepo)
        assertTrue(answer.contains("matching routes for '21G':"))
        assertTrue(answer.contains("Route 21G:"))
        assertTrue(answer.contains("[Bus]"))
    }

    @Test
    fun testPriority4_Runtime_TellMeAboutBus102() = runBlocking {
        val query = "Tell me about bus 102."
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("102", intent.target)

        val answer = QueryProcessor.processTransportQuery(intent, transportRepo)
        assertTrue(answer.contains("matching routes for '102':"))
        assertTrue(answer.contains("Route 102:"))
        assertTrue(answer.contains("[Bus]"))
    }

    @Test
    fun testPriority4_Runtime_CanIUseTheMetroToGetThere() = runBlocking {
        val query = "Can I use the metro to get there?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertNull(intent.target)
        assertEquals("subway", intent.mode)

        val answer = QueryProcessor.processTransportQuery(intent, transportRepo)
        assertTrue(answer.contains("matching subway routes:") || answer.contains("Metro") || answer.contains("Rail"))
    }

    // =========================================================================
    // 4. Phase 5: Location Validation & Permission Requirement Tests
    // =========================================================================

    @Test
    fun testOnlyNearbyIntentRequiresLocation() {
        // Queries that MUST NOT require location
        assertNotEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("What is route 5C?").subIntent)
        assertNotEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("Tell me about the Blue Line").subIntent)
        assertNotEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("What buses stop at Broadway?").subIntent)
        assertNotEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("Tell me about Marina Beach").subIntent)
        assertNotEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("Is Marina safe at night?").subIntent)
        assertNotEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("Help! Stalked near bus stop").subIntent)
        assertNotEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("hi").subIntent)

        // Queries that DO require location
        assertEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("Where is the nearest bus stop?").subIntent)
        assertEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("Metro near me").subIntent)
        assertEquals(TransportSubIntent.TRANSPORT_NEARBY, QueryProcessor.detectTransportIntent("Bus stop near me").subIntent)
    }

    @Test
    fun testCoordinateValidationLogic() {
        // Valid Chennai coordinates
        assertTrue(AppLocationManager.isValidCoordinate(13.0827, 80.2707))
        assertTrue(AppLocationManager.isValidCoordinate(13.0475, 80.2824))

        // Invalid coordinates
        assertFalse("NaN latitude must be rejected", AppLocationManager.isValidCoordinate(Double.NaN, 80.2707))
        assertFalse("NaN longitude must be rejected", AppLocationManager.isValidCoordinate(13.0827, Double.NaN))
        assertFalse("Infinite latitude must be rejected", AppLocationManager.isValidCoordinate(Double.POSITIVE_INFINITY, 80.2707))
        assertFalse("Infinite longitude must be rejected", AppLocationManager.isValidCoordinate(13.0827, Double.NEGATIVE_INFINITY))
        assertFalse("Out-of-range latitude must be rejected", AppLocationManager.isValidCoordinate(95.0, 80.2707))
        assertFalse("Out-of-range longitude must be rejected", AppLocationManager.isValidCoordinate(13.0827, 195.0))
        assertFalse("Null Island (0,0) must be rejected", AppLocationManager.isValidCoordinate(0.0, 0.0))
    }

    // =========================================================================
    // 5. Step 7: Natural "Which Transport?" Query Recognition
    // =========================================================================

    @Test
    fun testStep7_PositiveTransportQueries_IntentAndDestination() {
        // 1. "I want to go to Nexus Mall. Which transport should I use?"
        val q1 = "I want to go to Nexus Mall. Which transport should I use?"
        assertEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, QueryProcessor.classifyTravelIntent(q1).intent)
        val ti1 = QueryProcessor.detectTransportIntent(q1)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, ti1.subIntent)
        assertEquals("Nexus Vijaya Mall", ti1.destination)

        // 2. "Which transport should I use to reach Marina Beach?"
        val q2 = "Which transport should I use to reach Marina Beach?"
        assertEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, QueryProcessor.classifyTravelIntent(q2).intent)
        val ti2 = QueryProcessor.detectTransportIntent(q2)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, ti2.subIntent)
        assertEquals("Marina Beach", ti2.destination)

        // 3. "What transport can I take to Valluvar Kottam?"
        val q3 = "What transport can I take to Valluvar Kottam?"
        assertEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, QueryProcessor.classifyTravelIntent(q3).intent)
        val ti3 = QueryProcessor.detectTransportIntent(q3)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, ti3.subIntent)
        assertEquals("Valluvar Kottam", ti3.destination)

        // 4. "How can I travel to Phoenix Mall?"
        val q4 = "How can I travel to Phoenix Mall?"
        assertEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, QueryProcessor.classifyTravelIntent(q4).intent)
        val ti4 = QueryProcessor.detectTransportIntent(q4)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, ti4.subIntent)
        assertEquals("Phoenix Marketcity Chennai", ti4.destination)

        // 5. "How do I get to Government Museum by transport?"
        val q5 = "How do I get to Government Museum by transport?"
        assertEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, QueryProcessor.classifyTravelIntent(q5).intent)
        val ti5 = QueryProcessor.detectTransportIntent(q5)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, ti5.subIntent)
        assertTrue(
            ti5.destination == "Government Museum" ||
            ti5.destination == "Government Museum & National Art Gallery, Egmore"
        )

        // 6. "What should I take to Kapaleeshwarar Temple?"
        val q6 = "What should I take to Kapaleeshwarar Temple?"
        assertEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, QueryProcessor.classifyTravelIntent(q6).intent)
        val ti6 = QueryProcessor.detectTransportIntent(q6)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, ti6.subIntent)
        assertEquals("Arulmigu Kapaleeshwarar Temple", ti6.destination)

        // 7. "How can I reach Vandalur Zoo?"
        val q7 = "How can I reach Vandalur Zoo?"
        assertEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, QueryProcessor.classifyTravelIntent(q7).intent)
        val ti7 = QueryProcessor.detectTransportIntent(q7)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, ti7.subIntent)
        assertTrue(
            ti7.destination == "Arignar Anna Zoological Park (Vandalur Zoo)" ||
            ti7.destination == "Arignar Anna Zoological Park / Vandalur Zoo"
        )

        // 8. "Which bus should I take to Express Avenue?"
        val q8 = "Which bus should I take to Express Avenue?"
        assertEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, QueryProcessor.classifyTravelIntent(q8).intent)
        val ti8 = QueryProcessor.detectTransportIntent(q8)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, ti8.subIntent)
        assertEquals("bus", ti8.mode)
        assertEquals("Express Avenue", ti8.destination)

        // 9. "Which metro should I take to Citi Centre?"
        val q9 = "Which metro should I take to Citi Centre?"
        assertEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, QueryProcessor.classifyTravelIntent(q9).intent)
        val ti9 = QueryProcessor.detectTransportIntent(q9)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, ti9.subIntent)
        assertEquals("subway", ti9.mode)
        assertEquals("Chennai Citi Centre", ti9.destination)
    }

    @Test
    fun testStep7_NegativeTransportQueries_NotTransport() {
        // "How far is Nexus Mall?" -> DISTANCE_DIRECTIONS
        val q1 = "How far is Nexus Mall?"
        val res1 = QueryProcessor.classifyTravelIntent(q1)
        assertEquals(TravelIntent.DISTANCE_DIRECTIONS, res1.intent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent(q1).subIntent)

        // "Where is Nexus Mall?" -> not transport
        val q2 = "Where is Nexus Mall?"
        val res2 = QueryProcessor.classifyTravelIntent(q2)
        assertFalse(res2.intent == TravelIntent.TRANSPORT_ROUTE_SEARCH)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent(q2).subIntent)

        // "Tell me about Nexus Mall." -> DESTINATION_DETAILS
        val q3 = "Tell me about Nexus Mall."
        val res3 = QueryProcessor.classifyTravelIntent(q3)
        assertEquals(TravelIntent.DESTINATION_DETAILS, res3.intent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent(q3).subIntent)

        // "What are the timings of Nexus Mall?" -> DESTINATION_TIMING
        val q4 = "What are the timings of Nexus Mall?"
        val res4 = QueryProcessor.classifyTravelIntent(q4)
        assertEquals(TravelIntent.DESTINATION_TIMING, res4.intent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent(q4).subIntent)

        // "What can I do at Marina Beach?" -> ACTIVITY_PLANNING
        val q5 = "What can I do at Marina Beach?"
        val res5 = QueryProcessor.classifyTravelIntent(q5)
        assertEquals(TravelIntent.ACTIVITY_PLANNING, res5.intent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent(q5).subIntent)

        // "Is Valluvar Kottam open today?" -> DESTINATION_TIMING
        val q6 = "Is Valluvar Kottam open today?"
        val res6 = QueryProcessor.classifyTravelIntent(q6)
        assertEquals(TravelIntent.DESTINATION_TIMING, res6.intent)
        assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent(q6).subIntent)
    }

    @Test
    fun testGovernmentTransportQueryClassifiedAsTransportRouteSearch() {
        val query = "Suggest the any government transport to Marina Beach by my location"
        val result = QueryProcessor.classifyTravelIntent(query)
        assertEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, result.intent)
        assertNotNull(result.transportIntent)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, result.transportIntent?.subIntent)
        assertEquals("Marina Beach", result.transportIntent?.destination)
        assertNull(result.transportIntent?.origin)
    }

    @Test
    fun testNaturalTravelPhrasesWithoutAndWithTo() {
        val routeQueries = listOf(
            "I want to go vr mall",
            "I need to go to VR mall",
            "I want to travel to VR mall",
            "I am going to VR mall",
            "How can I go to VR mall"
        )
        for (q in routeQueries) {
            val result = QueryProcessor.classifyTravelIntent(q)
            assertEquals("Expected TRANSPORT_ROUTE_SEARCH for '$q'", TravelIntent.TRANSPORT_ROUTE_SEARCH, result.intent)
            assertEquals("VR Chennai", result.transportIntent?.destination)
        }

        // Existing DISTANCE_DIRECTIONS contract preserved for "want to go to <dest>"
        for (q in listOf("I want to go to VR mall", "I want to go to VR Chennai")) {
            val result = QueryProcessor.classifyTravelIntent(q)
            assertEquals("Expected DISTANCE_DIRECTIONS for '$q'", TravelIntent.DISTANCE_DIRECTIONS, result.intent)
            assertTrue(result.requiresLocation)
        }

        // Informational VR Chennai queries remain DESTINATION_DETAILS
        for (q in listOf("Tell me about VR Chennai", "What is VR Chennai?")) {
            val result = QueryProcessor.classifyTravelIntent(q)
            assertEquals("Expected DESTINATION_DETAILS for '$q'", TravelIntent.DESTINATION_DETAILS, result.intent)
            assertEquals(TransportSubIntent.NONE, QueryProcessor.detectTransportIntent(q).subIntent)
        }

        // Unrelated conversational query containing "go" must NOT become transport
        val unrelated = QueryProcessor.classifyTravelIntent("I want to go home and sleep")
        assertNotEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, unrelated.intent)

        // SmallTalk & existing transport regressions intact
        assertNotNull(SmallTalk.reply("Hi"))

        val theo = QueryProcessor.classifyTravelIntent("Which transport should I use to reach Theosophical Society?")
        assertEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, theo.intent)
        assertEquals("Theosophical Society, Adyar", theo.transportIntent?.destination)

        val metro = QueryProcessor.classifyTravelIntent("From Poonamallee Bypass to Vadapalani by metro")
        assertEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, metro.intent)
        assertEquals("subway", metro.transportIntent?.mode)

        val phoenix = QueryProcessor.classifyTravelIntent("Which transport should I use to reach Phoenix Market City Chennai?")
        assertEquals(TravelIntent.TRANSPORT_ROUTE_SEARCH, phoenix.intent)
        assertEquals("Phoenix Marketcity Chennai", phoenix.transportIntent?.destination)
    }
}
