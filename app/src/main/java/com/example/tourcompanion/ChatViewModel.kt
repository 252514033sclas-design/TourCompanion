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
    private val conversationHistory = ConversationHistory()

    fun setSpokenReplies(enabled: Boolean) {
        _spokenReplies.value = enabled
    }

    fun setLanguage(lang: String) {
        _language.value = lang
    }

    fun setUiState(state: UiState) {
        _uiState.value = state
    }

    fun handleInitialQuery(query: String?, answerRepository: AnswerRepository) {
        if (initialQueryHandled || query.isNullOrBlank()) return
        initialQueryHandled = true
        sendQuery(query, answerRepository)
    }

    fun sendQuery(query: String, answerRepository: AnswerRepository) {
        val userMsgId = UUID.randomUUID().toString()
        val userMsg = ChatMessage.UserText(userMsgId, query)

        val currentList = _messages.value.filterNot { it is ChatMessage.TypingIndicator }.toMutableList()
        currentList.add(userMsg)
        currentList.add(ChatMessage.TypingIndicator())
        _messages.value = currentList
        _uiState.value = UiState.THINKING

        conversationHistory.addUserMessage(query)
        val historySnapshot = conversationHistory.messages()

        viewModelScope.launch {
            val startTime = System.currentTimeMillis()

            val answer = withContext(Dispatchers.IO) {
                try {
                    answerRepository.answer(
                        question = query,
                        conversationHistory = historySnapshot
                    )
                } catch (_: Exception) {
                    null
                }
            }

            val elapsed = System.currentTimeMillis() - startTime
            if (elapsed < 600) {
                delay(600 - elapsed)
            }

            val semmozhiMsgId = UUID.randomUUID().toString()
            val fullText = answer?.text?.takeIf { it.isNotBlank() }
                ?: "I don't have verified information for that yet."
            if (answer != null && answer.text.isNotBlank()) {
                conversationHistory.addAssistantMessage(answer.text)
            }

            // Build rich card if steps exist
            val richCard = extractRichCard(query, fullText, answer)

            val initialSemmozhiMsg = ChatMessage.SemmozhiText(
                id = semmozhiMsgId,
                text = fullText,
                revealedText = "",
                isRevealing = true,
                richCard = richCard
            )

            val updatedList = _messages.value.filterNot { it is ChatMessage.TypingIndicator }.toMutableList()
            updatedList.add(initialSemmozhiMsg)
            _messages.value = updatedList

            if (!_spokenReplies.value) {
                _uiState.value = UiState.IDLE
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
            val totalLen = fullText.length
            // Stream smoothly at ~60fps (~1.4s total for typical answers, like ChatGPT token streaming)
            val chunkSize = maxOf(3, totalLen / 85)
            var cursor = 0
            while (cursor < totalLen) {
                cursor = minOf(totalLen, cursor + chunkSize)
                val currentText = fullText.substring(0, cursor)
                val list = _messages.value.toMutableList()
                val index = list.indexOfFirst { it.id == msgId }
                if (index != -1 && list[index] is ChatMessage.SemmozhiText) {
                    val msg = list[index] as ChatMessage.SemmozhiText
                    list[index] = msg.copy(revealedText = currentText, isRevealing = cursor < totalLen)
                    _messages.value = list
                }
                delay(16)
            }
            finishSpeechReveal(msgId)
        }
    }

    internal fun extractRichCard(query: String, fullText: String, answer: AnswerRepository.Answer?): RichCardData? {
        if (answer == null || fullText.isBlank()) return null
        if (answer.source != AnswerRepository.Source.TRANSPORT) return null

        val lower = fullText.lowercase()
        if (lower.startsWith("sure.") ||
            lower.startsWith("i can't access") ||
            lower.startsWith("the transport database") ||
            lower.contains("no routes matching") ||
            lower.contains("please specify a route") ||
            lower.contains("needs your location") ||
            lower.contains("unable to get your current location")
        ) {
            return null
        }

        val cardLines = mutableListOf<String>()

        // 1. Two-bus transfer pattern
        val leg1BusMatch = Regex(
            "1\\.\\s*Board\\s+Bus\\s+(.+?)\\s+at\\s+(.+?)\\s+and\\s+get\\s+down\\s+at\\s+([^.\\n]+)",
            RegexOption.IGNORE_CASE
        ).find(fullText)
        val leg2BusMatch = Regex(
            "2\\.\\s*At\\s+(.+?),\\s*change\\s+to\\s+Bus\\s+(.+?)\\s+and\\s+get\\s+down\\s+at\\s+([^.\\n]+)",
            RegexOption.IGNORE_CASE
        ).find(fullText)

        if (leg1BusMatch != null && leg2BusMatch != null) {
            val bus1 = leg1BusMatch.groupValues[1].trim()
            val alight1 = leg1BusMatch.groupValues[3].trim()
            val xfer = leg2BusMatch.groupValues[1].trim()
            val bus2 = leg2BusMatch.groupValues[2].trim()
            val alight2 = leg2BusMatch.groupValues[3].trim()

            cardLines.add("🚌 $bus1 → $alight1")
            cardLines.add("🔄 Change at $xfer")
            cardLines.add("🚌 $bus2 → $alight2")
            cardLines.add("2 buses")
        }

        // 2. Direct Bus pattern (multi-line or single-sentence)
        if (cardLines.isEmpty()) {
            val directBusMulti = Regex(
                "You can take Bus\\s+([^.\\n(]+?)(?:\\s+toward\\s+[^.\\n]+)?\\.[\\s\\S]*?Board at\\s+([^\\n]+?)\\s+and get down at\\s+([^.\\n]+)",
                RegexOption.IGNORE_CASE
            ).find(fullText)
            val directBusSingle = Regex(
                "You can take Bus\\s+(.+?)\\s+directly from\\s+(.+?)\\s+to\\s+([^.\\n]+)",
                RegexOption.IGNORE_CASE
            ).find(fullText)

            if (directBusMulti != null) {
                val busName = directBusMulti.groupValues[1].trim()
                val board = directBusMulti.groupValues[2].trim()
                val alight = directBusMulti.groupValues[3].trim()
                cardLines.add("🚌 $busName")
                cardLines.add("$board → $alight")
            } else if (directBusSingle != null) {
                val busName = directBusSingle.groupValues[1].trim()
                val board = directBusSingle.groupValues[2].trim()
                val alight = directBusSingle.groupValues[3].trim()
                cardLines.add("🚌 $busName")
                cardLines.add("$board → $alight")
            }
        }

        // 3. Metro transfer patterns
        val metroXferA = Regex(
            "1\\.\\s*Board the metro at\\s+(.+?)(?:\\s*\\(([^)]+)\\))?\\.\\s*2\\.\\s*Travel to\\s+([^.\\n]+)\\.\\s*3\\.\\s*Change to the metro(?:\\s*\\(([^)]+)\\))?\\.\\s*4\\.\\s*Get down at\\s+([^.\\n]+)",
            RegexOption.IGNORE_CASE
        ).find(fullText)
        val metroXferB = Regex(
            "Take the\\s+(.+?)\\s+from\\s+(.+?)\\s+and change at\\s+(.+?)\\s+for the\\s+([^.\\n]+)",
            RegexOption.IGNORE_CASE
        ).find(fullText)

        if (metroXferA != null) {
            val b1 = metroXferA.groupValues[1].trim()
            val line1 = metroXferA.groupValues[2].trim().ifBlank { "Metro" }
            val xfer = metroXferA.groupValues[3].trim()
            val line2 = metroXferA.groupValues[4].trim().ifBlank { "Metro" }
            val a2 = metroXferA.groupValues[5].trim()
            cardLines.add("🚇 $line1")
            cardLines.add("$b1 → $xfer")
            cardLines.add("🔄 Change at $xfer")
            cardLines.add("🚇 $line2 → $a2")
        } else if (metroXferB != null) {
            val line1 = metroXferB.groupValues[1].trim()
            val b1 = metroXferB.groupValues[2].trim()
            val xfer = metroXferB.groupValues[3].trim()
            val line2 = metroXferB.groupValues[4].trim()
            cardLines.add("🚇 $line1")
            cardLines.add("$b1 → $xfer")
            cardLines.add("🔄 Change at $xfer")
            cardLines.add("🚇 $line2 → Destination")
        }

        // 4. Direct Metro pattern
        val directMetro = Regex(
            "You can take the Metro\\s*\\(([^)]+)\\)\\.[\\s\\S]*?Board at\\s+([^\\n]+?)\\s+and get down at\\s+([^.\\n]+)",
            RegexOption.IGNORE_CASE
        ).find(fullText)
        if (directMetro != null && metroXferA == null && metroXferB == null) {
            val lineDesc = directMetro.groupValues[1].trim()
            val board = directMetro.groupValues[2].trim()
            val alight = directMetro.groupValues[3].trim()
            cardLines.add("🚇 $lineDesc")
            cardLines.add("$board → $alight")
        }

        // 5. Bullet route listing (e.g. "• Route 505: Avadi B.T TO Thiruvallur [Bus] - MTC")
        if (cardLines.isEmpty()) {
            val routeBullets = Regex("^•\\s*Route\\s+([^:]+):\\s*(.+?)\\s*\\[(Bus|Metro|Rail|Transit)\\].*$", setOf(RegexOption.MULTILINE, RegexOption.IGNORE_CASE))
                .findAll(fullText)
                .take(3)
                .toList()
            for (m in routeBullets) {
                val routeNum = m.groupValues[1].trim()
                val path = m.groupValues[2].trim().replace(Regex("\\s+TO\\s+", RegexOption.IGNORE_CASE), " → ")
                val mode = m.groupValues[3].trim()
                val icon = if (mode.equals("Metro", ignoreCase = true)) "🚇" else "🚌"
                cardLines.add("$icon $routeNum: $path")
            }
        }

        if (cardLines.isEmpty()) {
            return null
        }

        val steps = cardLines.take(4).map { StepItem(number = 0, text = it) }
        return RichCardData(title = "REMEMBER", steps = steps, directionsQuery = null)
    }

    override fun onCleared() {
        currentRevealJob?.cancel()
        super.onCleared()
    }
}
