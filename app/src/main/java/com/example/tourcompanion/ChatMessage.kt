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
        val richCard: RichCardData? = null
    ) : ChatMessage()

    data class TypingIndicator(override val id: String = "typing") : ChatMessage()
}

data class RichCardData(
    val title: String,
    val steps: List<StepItem>,
    val directionsQuery: String? = null
)

data class StepItem(
    val number: Int,
    val text: String,
    val duration: String? = null
)
