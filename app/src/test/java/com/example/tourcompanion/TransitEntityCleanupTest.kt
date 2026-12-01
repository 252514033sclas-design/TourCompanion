package com.example.tourcompanion

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Test

class TransitEntityCleanupTest {

    @Test
    fun testTransitSuffixCleanup() {
        val cases = listOf(
            "From avadi to Thiruvallur bus number",
            "From Avadi to Thiruvallur bus no",
            "From Avadi to Thiruvallur route number",
            "From Avadi to Thiruvallur route no",
            "From Avadi to Thiruvallur bus timings",
            "From Avadi to Thiruvallur route timing",
            "From Avadi to Thiruvallur route timings",
            "From Avadi to Thiruvallur bus details",
            "From Avadi to Thiruvallur route details"
        )

        for (query in cases) {
            val (origin, dest) = QueryProcessor.extractOriginDestination(query)
            assertEquals("Origin extraction failed for '$query'", "avadi", origin?.lowercase())
            assertEquals("Suffix cleanup failed for '$query'", "Thiruvallur", dest)
        }
    }

    @Test
    fun testFixC_BroadwayNormalization() {
        val broadwayQueries = listOf(
            "Poonamallee to broad way",
            "Poonamallee to Broad Way",
            "Poonamallee to Broadway",
            "From Poonamallee to broad way",
            "From Poonamallee to Broad Way",
            "From Poonamallee to Broadway"
        )

        for (query in broadwayQueries) {
            val (origin, dest) = QueryProcessor.extractOriginDestination(query)
            assertEquals("Origin resolution failed for '$query'", "Poonamallee", origin)
            assertEquals("Broadway normalization failed for '$query'", "Broadway", dest)

            val transportIntent = QueryProcessor.detectTransportIntent(query)
            assertNotNull("Transport intent should be detected for '$query'", transportIntent)
            assertEquals("Transport subintent should be ROUTE_SEARCH for '$query'",
                TransportSubIntent.TRANSPORT_ROUTE_SEARCH, transportIntent.subIntent)
        }
    }

    @Test
    fun testLegitimateBusTermsPreserved() {
        val (origin1, dest1) = QueryProcessor.extractOriginDestination("From Central to Poonamallee Bus Terminus")
        assertEquals("Poonamallee Bus Terminus", dest1)

        val (origin2, dest2) = QueryProcessor.extractOriginDestination("From Koyambedu to Vadapalani Bus Stop")
        assertEquals("Vadapalani Bus Stop", dest2)

        val (origin3, dest3) = QueryProcessor.extractOriginDestination("From Airport to Central Bus Stand")
        assertEquals("Central Bus Stand", dest3)

        val (origin4, dest4) = QueryProcessor.extractOriginDestination("From Airport to CMBT")
        assertEquals("CMBT", dest4)

        val (origin5, dest5) = QueryProcessor.extractOriginDestination("Poonamallee to Chennai Central")
        assertEquals("Poonamallee", origin5)
        assertEquals("Chennai Central", dest5)
    }

    @Test
    fun testNormalRoutingPreserved() {
        val (origin1, dest1) = QueryProcessor.extractOriginDestination("From Poonamallee to Marina Beach")
        assertEquals("Poonamallee", origin1)
        assertEquals("Marina Beach", dest1)

        val (origin2, dest2) = QueryProcessor.extractOriginDestination("From Avadi to Thiruvallur")
        assertEquals("Avadi", origin2)
        assertEquals("Thiruvallur", dest2)
    }
}
