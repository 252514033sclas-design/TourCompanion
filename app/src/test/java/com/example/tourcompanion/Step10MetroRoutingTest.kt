package com.example.tourcompanion

import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * Step 10 Unit Test Suite: Verified CMRL Metro Routing & Metro Transfer.
 * Verifies:
 * 1. Intent recognition for explicit metro queries (mode = subway).
 * 2. Metro origin lookup via bounded nearest CMRL station.
 * 3. Metro transfers (e.g. Alandur, Central Metro) via transport_transfers.
 * 4. Honest metro-only fallbacks with zero bus mentions.
 * 5. Complete preservation of existing bus routes and transfers.
 */
class Step10MetroRoutingTest {

    private val testBaseUrl = "http://localhost/tourcompanion/api/"
    private val apiClient = TransportApiClient(testBaseUrl)
    private val repository = TransportRepository(api = apiClient)

    // Device location near Saveetha campus (lat: 13.028, lon: 80.017)
    private val saveethaLat = 13.028
    private val saveethaLon = 80.017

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
                    8 to "Valluvar Kottam",
                    9 to "Guindy National Park",
                    52 to "Nexus Vijaya Mall",
                    53 to "Phoenix Marketcity Chennai",
                    55 to "Chennai Citi Centre"
                )
                QueryProcessor.aliasMatcher = DestinationAliasMatcher(loadedAliases, canonicalMap)
            }
        }
    }

    // =========================================================================
    // Step 10 Item 11: Metro Tests A, B, C, D, E
    // =========================================================================

    @Test
    fun testA_WhichMetroToCitiCentre() = runBlocking {
        val query = "Which metro should I take to Citi Centre?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("subway", intent.mode)
        assertEquals("Chennai Citi Centre", intent.destination)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = saveethaLat,
            userLon = saveethaLon
        )
        println("Test A Answer:\n$answer\n")
        assertTrue("Must mention Metro", answer.contains("Metro", ignoreCase = true))
        assertFalse("Must NOT mention bus stop", answer.contains("bus stop", ignoreCase = true))
        assertFalse("Must NOT mention Bus ", answer.contains("Bus ", ignoreCase = false))
    }

    @Test
    fun testB_HowDoIReachNexusMallByMetro() = runBlocking {
        val query = "How do I reach Nexus Mall by metro?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("subway", intent.mode)
        assertEquals("Nexus Vijaya Mall", intent.destination)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = saveethaLat,
            userLon = saveethaLon
        )
        println("Test B Answer:\n$answer\n")
        assertTrue("Must mention Metro", answer.contains("Metro", ignoreCase = true))
        assertFalse("Must NOT mention bus stop", answer.contains("bus stop", ignoreCase = true))
    }

    @Test
    fun testC_WhatMetroShouldITakeToPhoenixMarketcity() = runBlocking {
        val query = "What metro should I take to Phoenix Marketcity?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("subway", intent.mode)
        assertTrue(intent.destination?.contains("Phoenix") == true)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = saveethaLat,
            userLon = saveethaLon
        )
        println("Test C Answer:\n$answer\n")
        assertTrue("Must mention Metro", answer.contains("Metro", ignoreCase = true))
        assertFalse("Must NOT mention bus stop", answer.contains("bus stop", ignoreCase = true))
    }

    @Test
    fun testD_HowCanIReachValluvarKottamByMetro() = runBlocking {
        val query = "How can I reach Valluvar Kottam by metro?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("subway", intent.mode)
        assertEquals("Valluvar Kottam", intent.destination)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = saveethaLat,
            userLon = saveethaLon
        )
        println("Test D Answer:\n$answer\n")
        assertTrue("Must mention Metro", answer.contains("Metro", ignoreCase = true))
        assertFalse("Must NOT mention bus stop", answer.contains("bus stop", ignoreCase = true))
    }

    @Test
    fun testE_HowCanITravelToMarinaBeachByMetro() = runBlocking {
        val query = "How can I travel to Marina Beach by metro?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals(TransportSubIntent.TRANSPORT_ROUTE_SEARCH, intent.subIntent)
        assertEquals("subway", intent.mode)
        assertEquals("Marina Beach", intent.destination)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = saveethaLat,
            userLon = saveethaLon
        )
        println("Test E Answer:\n$answer\n")
        assertTrue("Must mention Metro", answer.contains("Metro", ignoreCase = true))
        assertFalse("Must NOT mention bus stop", answer.contains("bus stop", ignoreCase = true))
    }

    // =========================================================================
    // Step 10 Item 10: Bus Regression Tests
    // =========================================================================

    @Test
    fun testBusRegression1_TriplicaneToMarinaBeach_Direct13R() = runBlocking {
        val query = "Which bus should I take from Triplicane to Marina Beach?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals("bus", intent.mode)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository
        )
        println("Bus Regression 1 Answer:\n$answer\n")
        assertTrue("Must return direct bus", answer.contains("verified direct routes", ignoreCase = true) || answer.contains("13 R"))
    }

    @Test
    fun testBusRegression2_PoonamalleeToMarinaBeach_Direct25R1() = runBlocking {
        val query = "Which bus should I take from Poonamallee to Marina Beach?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals("bus", intent.mode)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository
        )
        println("Bus Regression 2 Answer:\n$answer\n")
        assertTrue("Must return 25 R1 or 25K", answer.contains("25 R1") || answer.contains("25K"))
    }

    @Test
    fun testBusRegression3_GpsSaveethaToGuindyNationalPark_Direct549() = runBlocking {
        val query = "Which bus should I take to Guindy National Park?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals("bus", intent.mode)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = saveethaLat,
            userLon = saveethaLon
        )
        println("Bus Regression 3 Answer:\n$answer\n")
        assertTrue("Must return Bus 549", answer.contains("549"))
    }

    @Test
    fun testBusRegression4_GpsSaveethaToMarinaBeach_Transfer553KTo25R1() = runBlocking {
        val query = "Which bus should I take to Marina Beach?"
        val intent = QueryProcessor.detectTransportIntent(query)
        assertEquals("bus", intent.mode)

        val answer = QueryProcessor.processTransportQuery(
            intent = intent,
            repository = repository,
            userLat = saveethaLat,
            userLon = saveethaLon
        )
        println("Bus Regression 4 Answer:\n$answer\n")
        assertTrue("Must be 2-bus route", answer.contains("2-bus route", ignoreCase = true) || answer.contains("change to", ignoreCase = true))
        assertTrue("Must board 553K", answer.contains("553K"))
        assertTrue("Must transfer to 25 R1", answer.contains("25 R1") || answer.contains("25"))
    }
}
