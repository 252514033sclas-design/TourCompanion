package com.example.tourcompanion

import org.junit.Assert.assertEquals
import org.junit.Test

class NameFormatterTest {

    @Test
    fun cleansTrailingDigits() {
        assertEquals("Besantgarden", NameFormatter.clean("Besantgarden1"))
    }

    @Test
    fun convertsAllCapsSingleWordToTitleCase() {
        assertEquals("Vadapalani", NameFormatter.clean("VADAPALANI"))
    }

    @Test
    fun fixesCapitalizedOrConnector() {
        assertEquals(
            "Kannagi Statue or Presidency College",
            NameFormatter.clean("Kannagi Statue Or Presidency College")
        )
    }

    @Test
    fun convertsAllCapsMultiWordToTitleCase() {
        assertEquals(
            "Poonamallee Bypass Metro",
            NameFormatter.clean("POONAMALLEE BYPASS METRO")
        )
    }

    @Test
    fun collapsesExtraSpacesAndHandlesBlank() {
        assertEquals("Marina Beach", NameFormatter.clean("  Marina   Beach  "))
        assertEquals("", NameFormatter.clean("   "))
        assertEquals("", NameFormatter.clean(null))
    }
}
