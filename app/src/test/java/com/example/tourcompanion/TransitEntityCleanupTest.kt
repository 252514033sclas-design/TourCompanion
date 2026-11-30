package com.example.tourcompanion

import org.junit.Assert.assertEquals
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
    fun testLegitimateBusTermsPreserved() {
        // Legitimate terminuses should NOT be stripped
        val (origin1, dest1) = QueryProcessor.extractOriginDestination("From Central to Poonamallee Bus Terminus")
        assertEquals("Poonamallee Bus Terminus", dest1)

        val (origin2, dest2) = QueryProcessor.extractOriginDestination("From Koyambedu to Vadapalani Bus Stop")
        assertEquals("Vadapalani Bus Stop", dest2)

        val (origin3, dest3) = QueryProcessor.extractOriginDestination("From Airport to Central Bus Stand")
        assertEquals("Central Bus Stand", dest3)

        val (origin4, dest4) = QueryProcessor.extractOriginDestination("From Airport to CMBT")
        assertEquals("CMBT", dest4)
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
