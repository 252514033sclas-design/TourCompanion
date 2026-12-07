package com.example.tourcompanion

sealed class ChatMessage {

    abstract val id: String

    data class UserText(
        override val id: String,
        val text: String,
        val timestamp: Long = System.currentTimeMillis()
    ) : ChatMessage()

    data class SemmozhiText(
        override val id: String,
        val text: String,
        val revealedText: String = text,
        val activeWordStart: Int = -1,
        val activeWordEnd: Int = -1,
        val isRevealing: Boolean = false,
        val richCard: RichCardData? = null,
        val retryQuery: String? = null,
        val followUpChips: List<String> = emptyList()
    ) : ChatMessage()

    data class TypingIndicator(
        override val id: String = "typing",
        val stageText: String = "Finding nearby stops..."
    ) : ChatMessage()
}

data class RichCardData(
    val title: String,
    val steps: List<StepItem>,
    val directionsQuery: String? = null,
    val bestOption: String? = null,
    val totalBuses: String? = null,
    val estimatedTime: String? = null,
    val estimatedFare: String? = null,
    val finalWalk: String? = null,
    val footnote: String? = null,
    val language: String = "en"
)

enum class StepKind { WALK, BUS, CHANGE, METRO, ARRIVE, INFO }

data class StepItem(
    val number: Int,
    val text: String,
    val duration: String? = null,
    val kind: StepKind = StepKind.INFO,
    val badge: String? = null
)
