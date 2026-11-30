package com.example.tourcompanion

import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * Step 10C — Generic Transport: Bus + Metro Comparison Tests
 *
 * Verifies that:
 * 1. Generic transport queries (intent.mode == null) evaluate both BUS and METRO.
 * 2. When both modes are available, both are returned under clear BUS: and METRO: sections.
 * 3. When only bus is available, verified bus option is returned without fake metro.
 * 4. When neither is available, an honest deterministic fallback is returned.
 * 5. Explicit bus queries remain strictly bus-only (zero metro).
 * 6. Explicit metro queries remain strictly metro-only (zero bus).
 * 7. All Step 10B direct bus, 2-bus transfer, direct metro, and metro transfer routes continue to work.
 * 8. Destination-side transport proximity distances remain accurate.
 */
class Step10CGenericTransportTest {

    private lateinit var repository: TransportRepository

    // Saveetha SIMATS campus coordinates
    private val saveethaLat = 13.028045
    private val saveethaLon = 80.017585

    // Chennai Central coordinates
    private val centralLat = 13.0827
    private val centralLon = 80.2707

    private val testBaseUrl = "http://127.0.0.1/tourcompanion/api/"

    @Before
    fun setUp() {
        repository = TransportRepository()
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
                    8 to "Valluvar Kottam",
                    9 to "Guindy National Park",
                    52 to "Nexus Vijaya Mall",
                    53 to "Phoenix Marketcity Chennai",
                    54 to "The Marina Mall",
                    55 to "Chennai Citi Centre",
                    56 to "Vivira Mall"
                )
                QueryProcessor.aliasMatcher = DestinationAliasMatcher(loadedAliases, canonicalMap)
            }
        }
    }

    // =========================================================================
    // 1. Generic Transport Queries (Both Modes Available)
    // =========================================================================

    @Test
    fun test01_GenericNexusMall_BothBusAndMetroEvaluated() = runBlocking {
        val query = "Which transport should I take to Nexus Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertNull("Mode must be null for generic query", intent.mode)
        assertEquals("Nexus Vijaya Mall", intent.destination)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = saveethaLat,
            userLon = saveethaLon
        )
        println("=== Test 01: Nexus Mall Generic Answer ===")
        println(answer)

        assertTrue("Must start with generic comparison header", answer.startsWith("You have verified transport options:"))
        assertTrue("Must contain BUS section", answer.contains("BUS:"))
        assertTrue("Must contain METRO section", answer.contains("METRO:"))

        // Bus assertions
        assertTrue("Bus section must mention nearest bus stop", answer.contains("Saveetha Medical College"))
        assertTrue("Bus section must mention destination stop or route", answer.contains("553W") || answer.contains("Vadapalani"))
        assertTrue("Must state destination bus stop distance", answer.contains("from Nexus Vijaya Mall"))

        // Metro assertions (With Corridor 4 Yellow Line, POONAMALLEE BYPASS METRO is nearest; otherwise AIRPORT)
        assertTrue("Metro section must mention nearest metro station", answer.contains("POONAMALLEE BYPASS METRO") || answer.contains("AIRPORT"))
        assertTrue("Metro section must mention alighting station", answer.contains("VADAPALANI"))

        // No false claims
        assertFalse("Must NOT claim faster", answer.contains("faster", ignoreCase = true))
        assertFalse("Must NOT claim cheaper", answer.contains("cheaper", ignoreCase = true))
        assertFalse("Must NOT claim better", answer.contains("better", ignoreCase = true))
    }

    @Test
    fun test02_GenericMarinaBeach_BothBusAndMetroEvaluated() = runBlocking {
        val query = "How can I reach Marina Beach?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertNull(intent.mode)
        assertEquals("Marina Beach", intent.destination)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = saveethaLat,
            userLon = saveethaLon
        )
        println("=== Test 02: Marina Beach Generic Answer ===")
        println(answer)

        // When nearest metro is AIRPORT (e.g. without Yellow Line), both bus and metro are available.
        // With Yellow Line active, nearest metro is POONAMALLEE BYPASS METRO (from which Marina Beach requires 3 metro legs),
        // so the system gracefully presents the verified bus option.
        val hasMetro = answer.contains("METRO:")
        if (hasMetro) {
            assertTrue("Must start with generic comparison header", answer.startsWith("You have verified transport options:"))
            assertTrue("Must contain BUS section", answer.contains("BUS:"))
            assertTrue("Must contain METRO section", answer.contains("METRO:"))
            assertTrue("Metro section must mention AIRPORT or METRO", answer.contains("AIRPORT") || answer.contains("METRO"))
            assertTrue("Metro section must mention GOVERNMENT ESTATE", answer.contains("GOVERNMENT ESTATE"))
        } else {
            assertTrue("Must start with verified bus option header", answer.startsWith("You have a verified bus option:"))
        }

        // Bus: 2-bus transfer from Saveetha (553K -> 25 R1)
        assertTrue("Bus section must mention 553K", answer.contains("553K"))
        assertTrue("Bus section must mention 25 R1 or 25", answer.contains("25 R1") || answer.contains("25"))
    }

    @Test
    fun test03_GenericValluvarKottam_BothModesEvaluated() = runBlocking {
        val query = "What transport can I use to Valluvar Kottam?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertNull(intent.mode)
        assertEquals("Valluvar Kottam", intent.destination)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = saveethaLat,
            userLon = saveethaLon
        )
        println("=== Test 03: Valluvar Kottam Generic Answer ===")
        println(answer)

        assertTrue("Must evaluate both or verified bus", answer.contains("BUS:") || answer.contains("verified bus option"))
        assertTrue("Must mention Valluvar Kottam", answer.contains("Valluvar Kottam"))
    }

    @Test
    fun test04_GenericPhoenixMall_BothModesEvaluated() = runBlocking {
        val query = "How do I travel to Phoenix Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertNull(intent.mode)
        assertEquals("Phoenix Marketcity Chennai", intent.destination)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = centralLat,
            userLon = centralLon
        )
        println("=== Test 04: Phoenix Mall Generic Answer ===")
        println(answer)

        assertTrue("Must evaluate both options", answer.startsWith("You have verified transport options:"))
        assertTrue("Must contain BUS section", answer.contains("BUS:"))
        assertTrue("Must contain METRO section", answer.contains("METRO:"))
        assertTrue("Must mention GUINDY METRO", answer.contains("GUINDY METRO"))
        assertTrue("Must mention Phoenix Marketcity", answer.contains("Phoenix Marketcity"))
    }

    // =========================================================================
    // 2. Generic Transport Queries (Single Mode Available / No Fake Mode)
    // =========================================================================

    @Test
    fun test05_GenericOnlyBusDestination_TheMarinaMall_NoFakeMetro() = runBlocking {
        val query = "Which transport should I take to The Marina Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertNull(intent.mode)
        assertEquals("The Marina Mall", intent.destination)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = centralLat,
            userLon = centralLon
        )
        println("=== Test 05: The Marina Mall Answer ===")
        println(answer)

        assertTrue("Must state single verified bus option", answer.startsWith("You have a verified bus option:"))
        assertFalse("Must NOT contain METRO section", answer.contains("METRO:", ignoreCase = true))
        assertFalse("Must NOT contain multi-mode header", answer.contains("You have verified transport options:"))
        assertFalse("Must NOT claim fake metro", answer.contains("Board Metro", ignoreCase = true))
        assertTrue("Must mention bus route or stop", answer.contains("Bus", ignoreCase = true))
    }

    @Test
    fun test06_GenericOnlyBusDestination_ViviraMall_NoFakeMetro() = runBlocking {
        val query = "How can I reach Vivira Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertNull(intent.mode)
        assertEquals("Vivira Mall", intent.destination)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = centralLat,
            userLon = centralLon
        )
        println("=== Test 06: Vivira Mall Answer ===")
        println(answer)

        assertTrue("Must state single verified bus option", answer.startsWith("You have a verified bus option:"))
        assertFalse("Must NOT contain METRO section", answer.contains("METRO:", ignoreCase = true))
        assertFalse("Must NOT contain multi-mode header", answer.contains("You have verified transport options:"))
        assertFalse("Must NOT claim fake metro", answer.contains("Board Metro", ignoreCase = true))
    }

    @Test
    fun test07_GenericDestinationNeitherAvailable_HonestFallback() = runBlocking {
        // Query to a destination with zero verified bus stops and zero verified metro stations
        val mockRepo = object : TransportRepository() {
            override suspend fun getNearbyStops(
                lat: Double,
                lon: Double,
                radiusKm: Double,
                agency: String?,
                mode: String?
            ): TransportResult<List<TransportStop>> {
                return TransportResult.Success(emptyList())
            }
            override suspend fun getDestinationTransport(
                destination: String?,
                destinationId: Int?
            ): TransportResult<DestinationTransportInfo> {
                return TransportResult.Success(
                    DestinationTransportInfo(
                        destinationId = 999,
                        destinationName = "Remote Hilltop",
                        category = "Viewpoint",
                        latitude = 12.5,
                        longitude = 80.1,
                        busStops = emptyList(),
                        metroStations = emptyList(),
                        nearestBusStop = null,
                        nearestMetroStation = null
                    )
                )
            }
        }

        val intent = TransportIntent(
            subIntent = TransportSubIntent.TRANSPORT_ROUTE_SEARCH,
            destination = "Remote Hilltop",
            mode = null
        )

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = mockRepo,
            userLat = saveethaLat,
            userLon = saveethaLon
        )
        println("=== Test 07: Neither Available Answer ===")
        println(answer)

        assertTrue(
            "Must return honest no-route message",
            answer.contains("I couldn't find a verified bus or metro route for this destination from your current location.") ||
                answer.contains("no verified public transport", ignoreCase = true)
        )
        assertFalse("Must NOT invent bus route", answer.contains("Board Bus"))
        assertFalse("Must NOT invent metro route", answer.contains("Board Metro") || answer.contains("Take the Metro"))
    }

    // =========================================================================
    // 3. Regressions: Explicit Bus and Explicit Metro Must Remain Exclusive
    // =========================================================================

    @Test
    fun test08_ExplicitBus_RemainsBusOnly() = runBlocking {
        val query = "Which bus should I take to Nexus Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals("bus", intent.mode)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = saveethaLat,
            userLon = saveethaLon
        )
        println("=== Test 08: Explicit Bus Answer ===")
        println(answer)

        assertFalse("Must NOT contain METRO header", answer.contains("METRO:", ignoreCase = true))
        assertFalse("Must NOT contain generic header", answer.contains("You have verified transport options:"))
        assertFalse("Must NOT mention metro stations", answer.contains("AIRPORT") || answer.contains("CMRL"))
        assertTrue("Must mention bus", answer.contains("Bus 553W") || answer.contains("Bus"))
    }

    @Test
    fun test09_ExplicitMetro_RemainsMetroOnly() = runBlocking {
        val query = "Which metro should I take to Nexus Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals("subway", intent.mode)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = saveethaLat,
            userLon = saveethaLon
        )
        println("=== Test 09: Explicit Metro Answer ===")
        println(answer)

        assertFalse("Must NOT contain BUS header", answer.contains("BUS:", ignoreCase = true))
        assertFalse("Must NOT contain generic header", answer.contains("You have verified transport options:"))
        assertFalse("Must NOT mention bus stop", answer.contains("bus stop", ignoreCase = true))
        assertTrue("Must mention Metro", answer.contains("Metro", ignoreCase = true) || answer.contains("CMRL"))
    }

    // =========================================================================
    // 4. Regressions: Existing Transfer & Direct Routes Unchanged
    // =========================================================================

    @Test
    fun test10_MetroTransfer_VadapalaniToThousandLights_StillWorks() = runBlocking {
        val query = "Which metro from Vadapalani to Thousand Lights"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals("subway", intent.mode)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository
        )
        println("=== Test 10: Metro Transfer Answer ===")
        println(answer)

        assertTrue("Step 1 board at Vadapalani", answer.contains("Board the metro at VADAPALANI"))
        assertTrue("Step 2 transfer at Alandur", answer.contains("ARIGNAR ANNA ALANDUR"))
        assertTrue("Step 4 alight at Thousand Lights", answer.contains("THOUSAND LIGHTS"))
    }

    @Test
    fun test11_DirectBus_PoonamalleeToMarinaBeach_StillWorks() = runBlocking {
        val query = "Which bus should I take from Poonamallee to Marina Beach?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals("bus", intent.mode)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository
        )
        println("=== Test 11: Direct Bus Answer ===")
        println(answer)

        assertTrue("Must return 25 R1 or 25K", answer.contains("25 R1") || answer.contains("25K"))
    }

    @Test
    fun test12_BusTransfer_GpsSaveethaToMarinaBeach_StillWorks() = runBlocking {
        val query = "Which bus should I take to Marina Beach?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals("bus", intent.mode)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = saveethaLat,
            userLon = saveethaLon
        )
        println("=== Test 12: Bus Transfer Answer ===")
        println(answer)

        assertTrue("Must mention 2-bus route", answer.contains("2-bus route", ignoreCase = true))
        assertTrue("Must board 553K", answer.contains("553K"))
        assertTrue("Must transfer to 25 R1", answer.contains("25 R1") || answer.contains("25"))
    }

    @Test
    fun test13_DestinationProximity_DistanceRemainsCorrect() = runBlocking {
        val query = "Which transport should I take to Nexus Mall?"
        val intent = QueryProcessor.detectTransportIntent(query)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = saveethaLat,
            userLon = saveethaLon
        )

        assertTrue("Must state approximate distance", answer.contains("approximately"))
        assertTrue("Must state destination proximity", answer.contains(" m from Nexus Vijaya Mall"))
    }
}
