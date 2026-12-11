package com.example.tourcompanion

import android.util.Log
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
import kotlinx.coroutines.withTimeoutOrNull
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

    private val _pendingOriginDestination = MutableStateFlow<String?>(null)
    val pendingOriginDestination: StateFlow<String?> = _pendingOriginDestination.asStateFlow()

    private var currentRevealJob: Job? = null
    private var initialQueryHandled = false
    private val conversationHistory = ConversationHistory()

    companion object {
        // Shared in-memory LRU cache of last 20 identical queries (query + language + origin), clearable from Settings
        private val sharedQueryCache = object : LinkedHashMap<String, AnswerRepository.Answer>(20, 0.75f, true) {
            override fun removeEldestEntry(eldest: MutableMap.MutableEntry<String, AnswerRepository.Answer>?): Boolean =
                size > 20
        }

        fun clearQueryCache() {
            synchronized(sharedQueryCache) {
                sharedQueryCache.clear()
            }
        }
    }

    private fun buildCacheKey(query: String, originHint: String?): String =
        "${query.trim().lowercase()}|${_language.value}|${originHint.orEmpty().trim().lowercase()}"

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

    fun showSavedExchange(question: String, answer: String) {
        if (initialQueryHandled || question.isBlank() || answer.isBlank()) return
        initialQueryHandled = true
        val userMsg = ChatMessage.UserText(UUID.randomUUID().toString(), question)
        val semmozhiMsg = ChatMessage.SemmozhiText(
            id = UUID.randomUUID().toString(),
            text = answer,
            revealedText = answer,
            isRevealing = false
        )
        _messages.value = listOf(userMsg, semmozhiMsg)
        _uiState.value = UiState.IDLE
    }

    fun sendQuery(query: String, answerRepository: AnswerRepository, originHint: String? = null) {
        val userMsgId = UUID.randomUUID().toString()
        val userMsg = ChatMessage.UserText(userMsgId, query)
        val cacheKey = buildCacheKey(query, originHint)
        val cachedAnswer = synchronized(sharedQueryCache) { sharedQueryCache[cacheKey] }

        val currentList = _messages.value
            .filterNot { it is ChatMessage.TypingIndicator }
            .map { msg ->
                if (msg is ChatMessage.SemmozhiText && msg.isRevealing) {
                    msg.copy(revealedText = msg.text, activeWordStart = -1, activeWordEnd = -1, isRevealing = false)
                } else msg
            }
            .toMutableList()
        currentList.add(userMsg)
        if (cachedAnswer == null) {
            currentList.add(ChatMessage.TypingIndicator(stageText = "Finding nearby stops..."))
        }
        _messages.value = currentList
        _uiState.value = if (cachedAnswer == null) UiState.THINKING else UiState.IDLE

        conversationHistory.addUserMessage(query)
        val historySnapshot = conversationHistory.messages()

        viewModelScope.launch {
            val startTime = System.currentTimeMillis()
            var stageJob: Job? = null

            val answer: AnswerRepository.Answer? = if (cachedAnswer != null) {
                Log.d("SemmozhiTiming", "Query='$query' | Source=CACHE | Elapsed=0ms | Lang=${_language.value} | Origin=${originHint.orEmpty()}")
                cachedAnswer
            } else {
                stageJob = launch {
                    val stages = listOf(
                        "Finding nearby stops...",
                        "Checking bus routes...",
                        "Preparing your answer..."
                    )
                    for (i in 1 until stages.size) {
                        delay(2000)
                        updateTypingStage(stages[i])
                    }
                }
                val timedResult = withTimeoutOrNull(20_000L) {
                    withContext(Dispatchers.IO) {
                        try {
                            answerRepository.answer(
                                question = query,
                                conversationHistory = historySnapshot
                            )
                        } catch (_: Exception) {
                            null
                        }
                    }
                }
                stageJob.cancel()
                val elapsed = System.currentTimeMillis() - startTime
                Log.d(
                    "SemmozhiTiming",
                    "Query='$query' | Source=${timedResult?.source ?: "TIMEOUT/ERROR"} | Elapsed=${elapsed}ms"
                )
                timedResult
            }

            val isTimeoutOrBlank = answer == null || answer.text.isBlank()
            if (!isTimeoutOrBlank && cachedAnswer == null && answer != null &&
                !answer.text.contains("require a connection", ignoreCase = true) &&
                !answer.needsOriginPrompt
            ) {
                synchronized(sharedQueryCache) { sharedQueryCache[cacheKey] = answer }
            }

            _pendingOriginDestination.value = if (answer?.needsOriginPrompt == true) answer.pendingDestination else null

            val semmozhiMsgId = UUID.randomUUID().toString()
            val fullText = if (isTimeoutOrBlank) {
                "Taking longer than usual. Tap to retry."
            } else {
                answer!!.text
            }
            if (!isTimeoutOrBlank && answer != null) {
                conversationHistory.addAssistantMessage(answer.text)
            }

            val richCard = if (isTimeoutOrBlank) null else extractRichCard(query, fullText, answer)
            val followUps = if (isTimeoutOrBlank) emptyList() else suggestFollowUpChips(query, fullText, answer)

            val initialSemmozhiMsg = ChatMessage.SemmozhiText(
                id = semmozhiMsgId,
                text = fullText,
                revealedText = if (cachedAnswer != null || isTimeoutOrBlank) fullText else "",
                isRevealing = cachedAnswer == null && !isTimeoutOrBlank,
                richCard = richCard,
                retryQuery = if (isTimeoutOrBlank) query else null,
                followUpChips = followUps
            )

            val updatedList = _messages.value.filterNot { it is ChatMessage.TypingIndicator }.toMutableList()
            updatedList.add(initialSemmozhiMsg)
            _messages.value = updatedList

            if (isTimeoutOrBlank || cachedAnswer != null) {
                _uiState.value = UiState.IDLE
            } else if (!_spokenReplies.value) {
                _uiState.value = UiState.IDLE
                startTypewriterReveal(semmozhiMsgId, fullText, richCard)
            } else {
                _uiState.value = UiState.SPEAKING
            }
        }
    }

    private fun updateTypingStage(stage: String) {
        val list = _messages.value.toMutableList()
        val idx = list.indexOfFirst { it is ChatMessage.TypingIndicator }
        if (idx != -1) {
            list[idx] = (list[idx] as ChatMessage.TypingIndicator).copy(stageText = stage)
            _messages.value = list
        }
    }

    private fun suggestFollowUpChips(
        query: String,
        fullText: String,
        answer: AnswerRepository.Answer?
    ): List<String> {
        if (answer?.source == AnswerRepository.Source.TRANSPORT ||
            fullText.contains("Board ", ignoreCase = true) ||
            fullText.contains("Bus ", ignoreCase = true) ||
            fullText.contains("Metro", ignoreCase = true)
        ) {
            return listOf("Fare?", "Return trip", "Nearby food")
        }
        if (answer?.source == AnswerRepository.Source.BACKEND ||
            query.contains("visit", ignoreCase = true) ||
            query.contains("beach", ignoreCase = true) ||
            query.contains("temple", ignoreCase = true)
        ) {
            return listOf("How to reach?", "Timings?", "Nearby places")
        }
        return emptyList()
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

        val steps = cardLines.take(4).map { rawLine ->
            val cleaned = NameFormatter.clean(rawLine)
            when {
                cleaned.startsWith("🚌") -> {
                    val badge = Regex("🚌\\s*([A-Za-z0-9]+(?:\\s*[A-Za-z0-9]{1,2})?)").find(cleaned)?.groupValues?.getOrNull(1)
                    StepItem(number = 0, text = cleaned.removePrefix("🚌").trim(), kind = StepKind.BUS, badge = badge)
                }
                cleaned.startsWith("🚇") -> StepItem(number = 0, text = cleaned.removePrefix("🚇").trim(), kind = StepKind.METRO, badge = "METRO")
                cleaned.startsWith("🔄") -> StepItem(number = 0, text = cleaned.removePrefix("🔄").trim(), kind = StepKind.CHANGE)
                cleaned.contains("walk", ignoreCase = true) -> StepItem(number = 0, text = cleaned, kind = StepKind.WALK)
                cleaned.matches(Regex("\\d+\\s+buses?", RegexOption.IGNORE_CASE)) -> StepItem(number = 0, text = cleaned, kind = StepKind.INFO)
                else -> StepItem(number = 0, text = cleaned, kind = StepKind.BUS)
            }
        }

        val busCount = steps.count { it.kind == StepKind.BUS }
        val metroCount = steps.count { it.kind == StepKind.METRO }
        val bestOpt = when {
            metroCount > 0 && busCount == 0 -> "CMRL Metro"
            busCount > 1 -> "2-Bus Transfer"
            busCount == 1 -> "Direct MTC Bus"
            else -> null
        }
        val finalWalkDist = Regex("(?:is\\s+approximately|approximately)\\s+(\\d+\\s*(?:m|km))\\s+from", RegexOption.IGNORE_CASE)
            .find(fullText)?.groupValues?.getOrNull(1)?.let { "~$it (approx.)" }
        val hasDistanceFootnote = fullText.contains("m away", ignoreCase = true) ||
            fullText.contains("km", ignoreCase = true) ||
            fullText.contains("approximately", ignoreCase = true)

        return RichCardData(
            title = "REMEMBER",
            steps = steps,
            directionsQuery = null,
            bestOption = bestOpt,
            totalBuses = if (busCount > 0) busCount.toString() else null,
            estimatedTime = null,
            estimatedFare = null,
            finalWalk = finalWalkDist,
            footnote = if (hasDistanceFootnote) "Distances are straight-line estimates." else null,
            language = _language.value
        )
    }

    override fun onCleared() {
        currentRevealJob?.cancel()
        super.onCleared()
    }
}
