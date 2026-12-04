package com.example.tourcompanion

import android.graphics.Color
import android.graphics.Typeface
import android.text.SpannableString
import android.text.SpannableStringBuilder
import android.text.Spanned
import android.text.style.ForegroundColorSpan
import android.text.style.StyleSpan
import android.view.LayoutInflater
import android.view.View
import android.view.ViewGroup
import android.widget.LinearLayout
import android.widget.TextView
import androidx.core.content.ContextCompat
import androidx.recyclerview.widget.DiffUtil
import androidx.recyclerview.widget.ListAdapter
import androidx.recyclerview.widget.RecyclerView

class ChatAdapter(
    private val onBubbleClick: (ChatMessage.SemmozhiText) -> Unit
) : ListAdapter<ChatMessage, RecyclerView.ViewHolder>(DiffCallback) {

    companion object {
        private const val TYPE_USER = 1
        private const val TYPE_SEMMOZHI = 2
        private const val TYPE_TYPING = 3

        private val DiffCallback = object : DiffUtil.ItemCallback<ChatMessage>() {
            override fun areItemsTheSame(oldItem: ChatMessage, newItem: ChatMessage): Boolean =
                oldItem.id == newItem.id

            override fun areContentsTheSame(oldItem: ChatMessage, newItem: ChatMessage): Boolean =
                oldItem == newItem
        }
    }

    override fun getItemViewType(position: Int): Int = when (getItem(position)) {
        is ChatMessage.UserText -> TYPE_USER
        is ChatMessage.SemmozhiText -> TYPE_SEMMOZHI
        is ChatMessage.TypingIndicator -> TYPE_TYPING
    }

    override fun onCreateViewHolder(parent: ViewGroup, viewType: Int): RecyclerView.ViewHolder {
        val inflater = LayoutInflater.from(parent.context)
        return when (viewType) {
            TYPE_USER -> UserViewHolder(inflater.inflate(R.layout.item_chat_bubble_user, parent, false))
            TYPE_SEMMOZHI -> SemmozhiViewHolder(inflater.inflate(R.layout.item_chat_bubble_semmozhi, parent, false))
            else -> TypingViewHolder(inflater.inflate(R.layout.item_chat_typing_indicator, parent, false))
        }
    }

    override fun onBindViewHolder(holder: RecyclerView.ViewHolder, position: Int) {
        when (val item = getItem(position)) {
            is ChatMessage.UserText -> (holder as UserViewHolder).bind(item)
            is ChatMessage.SemmozhiText -> (holder as SemmozhiViewHolder).bind(item, onBubbleClick)
            is ChatMessage.TypingIndicator -> (holder as TypingViewHolder).bind()
        }
    }

    class UserViewHolder(itemView: View) : RecyclerView.ViewHolder(itemView) {
        private val text: TextView = itemView.findViewById(R.id.userBubbleText)
        fun bind(item: ChatMessage.UserText) {
            text.text = item.text
        }
    }

    class SemmozhiViewHolder(itemView: View) : RecyclerView.ViewHolder(itemView) {
        private val bubbleText: TextView = itemView.findViewById(R.id.semmozhiBubbleText)
        private val bubbleCard: View = itemView.findViewById(R.id.semmozhiBubbleCard)
        private val richContainer: ViewGroup = itemView.findViewById(R.id.richCardContainer)

        fun bind(item: ChatMessage.SemmozhiText, onBubbleClick: (ChatMessage.SemmozhiText) -> Unit) {
            val fullText = item.revealedText
            val primaryColor = ContextCompat.getColor(itemView.context, R.color.primary)
            val formatted = formatSemmozhiText(fullText, primaryColor)
            if (item.activeWordStart >= 0 && item.activeWordEnd > item.activeWordStart && item.activeWordEnd <= formatted.length) {
                val spannable = SpannableStringBuilder(formatted)
                spannable.setSpan(
                    ForegroundColorSpan(primaryColor),
                    item.activeWordStart,
                    item.activeWordEnd,
                    Spanned.SPAN_EXCLUSIVE_EXCLUSIVE
                )
                bubbleText.text = spannable
            } else {
                bubbleText.text = formatted
            }

            bubbleCard.setOnClickListener {
                if (item.isRevealing) {
                    onBubbleClick(item)
                }
            }

            // Rich Card rendering
            val card = item.richCard
            if (card != null && !item.isRevealing) {
                richContainer.visibility = View.VISIBLE
                richContainer.removeAllViews()

                val cardView = LayoutInflater.from(itemView.context)
                    .inflate(R.layout.item_chat_rich_card, richContainer, false)

                cardView.findViewById<TextView>(R.id.richCardTitle).text = card.title

                val stepsContainer = cardView.findViewById<LinearLayout>(R.id.richCardStepsContainer)
                stepsContainer.removeAllViews()

                card.steps.forEach { step ->
                    val stepRow = LinearLayout(itemView.context).apply {
                        orientation = LinearLayout.HORIZONTAL
                        setPadding(0, 4, 0, 4)
                    }

                    if (step.number > 0) {
                        val badge = TextView(itemView.context).apply {
                            text = step.number.toString()
                            setTextColor(ContextCompat.getColor(context, R.color.primary))
                            textSize = 12f
                            gravity = android.view.Gravity.CENTER
                            background = ContextCompat.getDrawable(context, R.drawable.bg_icon_circle)
                            layoutParams = LinearLayout.LayoutParams(
                                (20 * resources.displayMetrics.density).toInt(),
                                (20 * resources.displayMetrics.density).toInt()
                            )
                        }
                        stepRow.addView(badge)
                    }

                    val stepText = TextView(itemView.context).apply {
                        text = step.text
                        setTextColor(ContextCompat.getColor(context, R.color.text_primary))
                        textSize = 13.5f
                        setPadding(if (step.number > 0) 12 else 0, 0, 4, 0)
                        layoutParams = LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f)
                    }

                    stepRow.addView(stepText)

                    if (!step.duration.isNullOrBlank()) {
                        val durationText = TextView(itemView.context).apply {
                            text = step.duration
                            setTextColor(ContextCompat.getColor(context, R.color.text_secondary))
                            textSize = 12f
                        }
                        stepRow.addView(durationText)
                    }

                    stepsContainer.addView(stepRow)
                }

                richContainer.addView(cardView)
            } else {
                richContainer.visibility = View.GONE
            }
        }
    }

    class TypingViewHolder(itemView: View) : RecyclerView.ViewHolder(itemView) {
        fun bind() {
            // Typing indicator animation
        }
    }
}

private fun formatSemmozhiText(raw: String, primaryColor: Int): CharSequence {
    if (raw.isBlank()) return raw

    val sb = SpannableStringBuilder()
    val lines = raw.split("\n")
    val numberedRegex = Regex("""^(\d+\.\s+[^(\n]+)""")
    val boldLabelRegex = Regex("""^((?:•\s*)?(?:Time budget|Transit tip|Recommended verified stops[^:]*|Timings|Entry Fee|How to Reach|Best Time):)""", RegexOption.IGNORE_CASE)

    lines.forEachIndexed { idx, originalLine ->
        val lineStart = sb.length
        // Strip **markdown** bold markers and style them cleanly
        var line = originalLine
        val boldRanges = mutableListOf<IntRange>()
        val mdBold = Regex("""\*\*(.+?)\*\*""")
        var offset = 0
        val cleanBuilder = StringBuilder()
        for (match in mdBold.findAll(line)) {
            cleanBuilder.append(line, offset, match.range.first)
            val startInClean = cleanBuilder.length
            cleanBuilder.append(match.groupValues[1])
            boldRanges.add(startInClean until cleanBuilder.length)
            offset = match.range.last + 1
        }
        cleanBuilder.append(line, offset, line.length)
        line = cleanBuilder.toString()

        sb.append(line)

        for (r in boldRanges) {
            sb.setSpan(StyleSpan(Typeface.BOLD), lineStart + r.first, lineStart + r.last + 1, Spanned.SPAN_EXCLUSIVE_EXCLUSIVE)
        }

        val numMatch = numberedRegex.find(line)
        if (numMatch != null) {
            val end = lineStart + numMatch.groupValues[1].trimEnd().length
            sb.setSpan(StyleSpan(Typeface.BOLD), lineStart, end, Spanned.SPAN_EXCLUSIVE_EXCLUSIVE)
            sb.setSpan(ForegroundColorSpan(primaryColor), lineStart, end, Spanned.SPAN_EXCLUSIVE_EXCLUSIVE)
        } else {
            val labelMatch = boldLabelRegex.find(line)
            if (labelMatch != null) {
                val end = lineStart + labelMatch.groupValues[1].length
                sb.setSpan(StyleSpan(Typeface.BOLD), lineStart, end, Spanned.SPAN_EXCLUSIVE_EXCLUSIVE)
                sb.setSpan(ForegroundColorSpan(Color.parseColor("#0F172A")), lineStart, end, Spanned.SPAN_EXCLUSIVE_EXCLUSIVE)
            }
        }

        if (idx < lines.lastIndex) sb.append("\n")
    }
    return sb
}
