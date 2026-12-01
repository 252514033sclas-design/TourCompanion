package com.example.tourcompanion

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class ChatViewModelTest {

    @Test
    fun testInitialStateAndSpokenRepliesToggle() {
        val viewModel = ChatViewModel()
        assertEquals(ChatViewModel.UiState.IDLE, viewModel.uiState.value)
        assertEquals("en", viewModel.language.value)
        assertTrue(viewModel.spokenReplies.value)

        viewModel.setSpokenReplies(false)
        assertFalse(viewModel.spokenReplies.value)

        viewModel.setLanguage("ta")
        assertEquals("ta", viewModel.language.value)
    }

    @Test
    fun testUiStateTransitions() {
        val viewModel = ChatViewModel()
        viewModel.setUiState(ChatViewModel.UiState.LISTENING)
        assertEquals(ChatViewModel.UiState.LISTENING, viewModel.uiState.value)

        viewModel.setUiState(ChatViewModel.UiState.THINKING)
        assertEquals(ChatViewModel.UiState.THINKING, viewModel.uiState.value)

        viewModel.setUiState(ChatViewModel.UiState.SPEAKING)
        assertEquals(ChatViewModel.UiState.SPEAKING, viewModel.uiState.value)
    }

    @Test
    fun testA_DirectBusCreatesRememberFlashCardWithoutFullProse() {
        val viewModel = ChatViewModel()
        val text = "You can take Bus 13 R directly from Triplicane to Marina Beach."
        val answer = AnswerRepository.Answer(text, AnswerRepository.Source.TRANSPORT)

        val card = viewModel.extractRichCard("bus to Marina Beach", text, answer)
        assertNotNull(card)
        assertEquals("REMEMBER", card!!.title)
        assertNull(card.directionsQuery)
        assertEquals(2, card.steps.size)
        assertTrue(card.steps[0].text.contains("13 R"))
        assertTrue(card.steps[1].text.contains("Triplicane → Marina Beach"))
    }

    @Test
    fun testB_TwoBusTransferCreatesCompactRememberCard() {
        val viewModel = ChatViewModel()
        val query = "Suggest the any government transport to Marina Beach by my location"
        val routeText = """
            You have a verified bus option:

            Your nearest verified bus stop is Saveetha Medical College (approximately 618 m away).

            No direct bus was found. You can take a 2-bus route:

            1. Board Bus 553K at Saveetha Medical College and get down at Poonamallee.
            2. At Poonamallee, change to Bus 25 R1 and get down at Kannagi Statue Or Presidency College.

            Kannagi Statue Or Presidency College is approximately 251 m from Marina Beach.
        """.trimIndent()
        val answer = AnswerRepository.Answer(routeText, AnswerRepository.Source.TRANSPORT)

        val card = viewModel.extractRichCard(query, routeText, answer)
        assertNotNull("2-bus route must produce REMEMBER card", card)
        assertEquals("REMEMBER", card!!.title)
        assertTrue(card.steps.any { it.text.contains("553K") && it.text.contains("Poonamallee") })
        assertTrue(card.steps.any { it.text.contains("Change at Poonamallee") })
        assertTrue(card.steps.any { it.text.contains("25 R1") && it.text.contains("Kannagi Statue") })
        assertFalse(card.steps.any { it.text.contains("Your nearest verified bus stop") })
    }

    @Test
    fun testC_MetroTransferCreatesCompactRememberCard() {
        val viewModel = ChatViewModel()
        val text = "Take the Yellow Line from Poonamallee Bypass and change at Vadapalani for the Green Line."
        val answer = AnswerRepository.Answer(text, AnswerRepository.Source.TRANSPORT)

        val card = viewModel.extractRichCard("metro to Anna Nagar", text, answer)
        assertNotNull(card)
        assertEquals("REMEMBER", card!!.title)
        assertTrue(card.steps.any { it.text.contains("Yellow Line") })
        assertTrue(card.steps.any { it.text.contains("Change at Vadapalani") })
        assertTrue(card.steps.any { it.text.contains("Green Line") })
    }

    @Test
    fun testD_NearbyMallDoesNotCreateRememberCard() {
        val viewModel = ChatViewModel()
        val query = "What malls are near Marina Beach?"
        val text = "Chennai Citi Centre (1.7 km), Express Avenue (2.2 km), Ampa Skywalk (7.2 km) are the nearest malls near Marina Beach."
        val answer = AnswerRepository.Answer(text, AnswerRepository.Source.BACKEND)

        assertNull(viewModel.extractRichCard(query, text, answer))
    }

    @Test
    fun testE_DestinationDetailsDoesNotCreateRememberCard() {
        val viewModel = ChatViewModel()
        val text = "Marina Beach is an iconic natural urban beach stretching along the Coromandel Coast of the Bay of Bengal in Chennai."
        val answer = AnswerRepository.Answer(text, AnswerRepository.Source.BACKEND)

        assertNull(viewModel.extractRichCard("Tell me about Marina Beach", text, answer))
    }

    @Test
    fun testF_SmallTalkDoesNotCreateRememberCard() {
        val viewModel = ChatViewModel()
        val answer = AnswerRepository.Answer("Super! What would you like to know?", AnswerRepository.Source.SMALL_TALK)

        assertNull(viewModel.extractRichCard("Ok", answer.text, answer))
    }

    @Test
    fun testG_OutOfScopeAndClarificationsDoNotCreateRememberCard() {
        val viewModel = ChatViewModel()

        val outOfScope = AnswerRepository.Answer(
            "Verified travel information for Ooty is not available right now.",
            AnswerRepository.Source.LOCAL
        )
        assertNull(viewModel.extractRichCard("I want to travel to ooty", outOfScope.text, outOfScope))

        val clarification = AnswerRepository.Answer(
            "Sure. Where are you travelling from, and where do you want to go?",
            AnswerRepository.Source.TRANSPORT
        )
        assertNull(viewModel.extractRichCard("Which bus should I take?", clarification.text, clarification))
    }
}
