package com.example.tourcompanion

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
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
}
