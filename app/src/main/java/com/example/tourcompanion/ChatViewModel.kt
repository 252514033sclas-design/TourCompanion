package com.example.tourcompanion

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import java.util.UUID

class ChatViewModel : ViewModel() {

    enum class UiState { IDLE, LISTENING, THINKING, SPEAKING }

    private val _messages = MutableStateFlow<List<ChatMessage>>(emptyList())
    val messages: StateFlow<List<ChatMessage>> = _messages.asStateFlow()

    private val _uiState = MutableStateFlow(UiState.IDLE)
    val uiState: StateFlow<UiState> = _uiState.asStateFlow()

    private val _language = MutableStateFlow("en")
    val language: StateFlow<String> = _language.asStateFlow()

    private val _spokenReplies = MutableStateFlow(true)
    val spokenReplies: StateFlow<Boolean> = _spokenReplies.asStateFlow()

    private var currentRevealJob: Job? = null
    private var initialQueryHandled = false

    fun setSpokenReplies(enabled: Boolean) {
        _spokenReplies.value = enabled
    }

    fun setLanguage(lang: String) {
        _language.value = lang
    }

    fun setUiState(state: UiState) {
        _uiState.value = state
    }

    fun handleInitialQuery(query: String?, queryProcessor: QueryProcessor) {
        if (initialQueryHandled || query.isNullOrBlank()) return
        initialQueryHandled = true
        sendQuery(query, queryProcessor)
    }

    fun sendQuery(query: String, queryProcessor: QueryProcessor) {
        val userMsgId = UUID.randomUUID().toString()
        val userMsg = ChatMessage.UserText(userMsgId, query)

        val currentList = _messages.value.filterNot { it is ChatMessage.TypingIndicator }.toMutableList()
        currentList.add(userMsg)
        currentList.add(ChatMessage.TypingIndicator())
        _messages.value = currentList
        _uiState.value = UiState.THINKING

        viewModelScope.launch {
            val startTime = System.currentTimeMillis()

            val answer = withContext(Dispatchers.IO) {
                queryProcessor.processQuery(query)
            }

            val elapsed = System.currentTimeMillis() - startTime
            if (elapsed < 600) {
                delay(600 - elapsed)
            }

            val semmozhiMsgId = UUID.randomUUID().toString()
            val fullText = answer?.answer ?: "I don't have verified information for that yet."

            // Build rich card if steps exist
            val richCard = extractRichCard(query, fullText, answer)

            val initialSemmozhiMsg = ChatMessage.SemmozhiText(
                id = semmozhiMsgId,
                text = fullText,
                revealedText = if (_spokenReplies.value) "" else fullText.split(" ").firstOrNull() ?: "",
                isRevealing = true,
                richCard = richCard
            )

            val updatedList = _messages.value.filterNot { it is ChatMessage.TypingIndicator }.toMutableList()
            updatedList.add(initialSemmozhiMsg)
            _messages.value = updatedList

            if (!_spokenReplies.value) {
                startTypewriterReveal(semmozhiMsgId, fullText, richCard)
            } else {
                _uiState.value = UiState.SPEAKING
            }
        }
    }

    fun updateWordHighlight(msgId: String, start: Int, end: Int) {
        val list = _messages.value.toMutableList()
        val index = list.indexOfFirst { it.id == msgId }
        if (index != -1 && list[index] is ChatMessage.SemmozhiText) {
            val currentMsg = list[index] as ChatMessage.SemmozhiText
            val revealed = if (end <= currentMsg.text.length) currentMsg.text.substring(0, end) else currentMsg.text
            list[index] = currentMsg.copy(
                revealedText = revealed,
                activeWordStart = start,
                activeWordEnd = end,
                isRevealing = true
            )
            _messages.value = list
        }
    }

    fun finishSpeechReveal(msgId: String) {
        val list = _messages.value.toMutableList()
        val index = list.indexOfFirst { it.id == msgId }
        if (index != -1 && list[index] is ChatMessage.SemmozhiText) {
            val currentMsg = list[index] as ChatMessage.SemmozhiText
            list[index] = currentMsg.copy(
                revealedText = currentMsg.text,
                activeWordStart = -1,
                activeWordEnd = -1,
                isRevealing = false
            )
            _messages.value = list
        }
        _uiState.value = UiState.IDLE
    }

    fun skipReveal(msgId: String) {
        currentRevealJob?.cancel()
        finishSpeechReveal(msgId)
    }

    private fun startTypewriterReveal(msgId: String, fullText: String, richCard: RichCardData?) {
        currentRevealJob?.cancel()
        currentRevealJob = viewModelScope.launch {
            val words = fullText.split(" ")
            var currentText = ""
            for (i in words.indices) {
                currentText += if (i == 0) words[i] else " " + words[i]
                val list = _messages.value.toMutableList()
                val index = list.indexOfFirst { it.id == msgId }
                if (index != -1 && list[index] is ChatMessage.SemmozhiText) {
                    val msg = list[index] as ChatMessage.SemmozhiText
                    list[index] = msg.copy(revealedText = currentText, isRevealing = i < words.size - 1)
                    _messages.value = list
                }
                delay(40)
            }
            finishSpeechReveal(msgId)
        }
    }

    private fun extractRichCard(query: String, fullText: String, answer: TravelTip?): RichCardData? {
        if (answer == null) return null
        val topic = answer.topic
        if (topic.contains("Step", ignoreCase = true) || topic.contains("Route", ignoreCase = true) || fullText.contains("1.") || fullText.contains("Step")) {
            val steps = mutableListOf<StepItem>()
            val lines = fullText.split("\n", ". ")
            var stepNum = 1
            for (line in lines) {
                val clean = line.trim()
                if (clean.isNotBlank() && stepNum <= 4) {
                    steps.add(StepItem(stepNum, clean))
                    stepNum++
                }
            }
            if (steps.isNotEmpty()) {
                return RichCardData(title = topic, steps = steps, directionsQuery = query)
            }
        }
        return null
    }

    override fun onCleared() {
        currentRevealJob?.cancel()
        super.onCleared()
    }
}
