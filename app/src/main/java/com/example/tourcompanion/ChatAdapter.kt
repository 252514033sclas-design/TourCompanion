package com.example.tourcompanion

import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.text.SpannableStringBuilder
import android.text.Spanned
import android.text.style.ForegroundColorSpan
import android.text.style.StyleSpan
import android.view.Gravity
import android.view.LayoutInflater
import android.view.View
import android.view.ViewGroup
import android.widget.LinearLayout
import android.widget.TextView
import android.widget.Toast
import androidx.core.content.ContextCompat
import androidx.recyclerview.widget.DiffUtil
import androidx.recyclerview.widget.ListAdapter
import androidx.recyclerview.widget.RecyclerView

class ChatAdapter(
    private val onBubbleClick: (ChatMessage.SemmozhiText) -> Unit,
    private val onRetryClick: (String) -> Unit = {}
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
            is ChatMessage.SemmozhiText -> (holder as SemmozhiViewHolder).bind(item, onBubbleClick, onRetryClick)
            is ChatMessage.TypingIndicator -> (holder as TypingViewHolder).bind(item)
        }
    }

    class UserViewHolder(itemView: View) : RecyclerView.ViewHolder(itemView) {
        private val text: TextView = itemView.findViewById(R.id.userBubbleText)
        fun bind(item: ChatMessage.UserText) {
            val dm = itemView.resources.displayMetrics
            text.maxWidth = minOf((dm.widthPixels * 0.78f).toInt(), (520 * dm.density).toInt())
            text.text = item.text
        }
    }

    class SemmozhiViewHolder(itemView: View) : RecyclerView.ViewHolder(itemView) {
        private val bubbleText: TextView = itemView.findViewById(R.id.semmozhiBubbleText)
        private val bubbleCard: View = itemView.findViewById(R.id.semmozhiBubbleCard)
        private val retryButton: View = itemView.findViewById(R.id.retryQueryButton)
        private val richContainer: ViewGroup = itemView.findViewById(R.id.richCardContainer)

        fun bind(
            item: ChatMessage.SemmozhiText,
            onBubbleClick: (ChatMessage.SemmozhiText) -> Unit,
            onRetryClick: (String) -> Unit
        ) {
            val dm = itemView.resources.displayMetrics
            bubbleText.maxWidth = minOf((dm.widthPixels * 0.76f).toInt(), (520 * dm.density).toInt())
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

            bubbleCard.setOnLongClickListener {
                val cm = itemView.context.getSystemService(Context.CLIPBOARD_SERVICE) as? ClipboardManager
                cm?.setPrimaryClip(ClipData.newPlainText("Semmozhi Reply", item.text))
                Toast.makeText(itemView.context, "Copied reply", Toast.LENGTH_SHORT).show()
                true
            }

            if (!item.retryQuery.isNullOrBlank()) {
                retryButton.visibility = View.VISIBLE
                retryButton.setOnClickListener { onRetryClick(item.retryQuery) }
            } else {
                retryButton.visibility = View.GONE
            }

            val card = item.richCard
            if (card != null && !item.isRevealing) {
                richContainer.visibility = View.VISIBLE
                richContainer.removeAllViews()

                val cardView = LayoutInflater.from(itemView.context)
                    .inflate(R.layout.item_chat_rich_card, richContainer, false)

                cardView.findViewById<TextView>(R.id.richCardTitle).text = card.title

                val metaContainer = cardView.findViewById<LinearLayout>(R.id.richCardMetaContainer)
                val labels = localizedCardLabels(card.language)
                val metaRows = listOfNotNull(
                    card.bestOption?.takeIf { it.isNotBlank() }?.let { labels.bestOption to it },
                    card.totalBuses?.takeIf { it.isNotBlank() }?.let { labels.totalBuses to it },
                    card.estimatedTime?.takeIf { it.isNotBlank() }?.let { labels.estimatedTime to it },
                    card.estimatedFare?.takeIf { it.isNotBlank() }?.let { labels.estimatedFare to it },
                    card.finalWalk?.takeIf { it.isNotBlank() }?.let { labels.finalWalk to it }
                )
                if (metaRows.isNotEmpty()) {
                    metaContainer.visibility = View.VISIBLE
                    metaRows.forEach { (label, value) ->
                        val row = TextView(itemView.context).apply {
                            val sb = SpannableStringBuilder("$label: $value")
                            sb.setSpan(StyleSpan(Typeface.BOLD), 0, label.length + 1, Spanned.SPAN_EXCLUSIVE_EXCLUSIVE)
                            text = sb
                            textSize = 12.5f
                            setTextColor(Color.parseColor("#334155"))
                            setPadding(0, 2, 0, 2)
                        }
                        metaContainer.addView(row)
                    }
                } else {
                    metaContainer.visibility = View.GONE
                }

                val stepsContainer = cardView.findViewById<LinearLayout>(R.id.richCardStepsContainer)
                stepsContainer.removeAllViews()

                val density = itemView.resources.displayMetrics.density
                card.steps.forEach { step ->
                    val stepRow = LinearLayout(itemView.context).apply {
                        orientation = LinearLayout.HORIZONTAL
                        gravity = Gravity.CENTER_VERTICAL
                        setPadding(0, (5 * density).toInt(), 0, (5 * density).toInt())
                    }

                    val iconText = when (step.kind) {
                        StepKind.WALK -> "🚶"
                        StepKind.BUS -> "🚌"
                        StepKind.CHANGE -> "🔄"
                        StepKind.METRO -> "🚇"
                        StepKind.ARRIVE -> "📍"
                        StepKind.INFO -> "•"
                    }
                    val iconView = TextView(itemView.context).apply {
                        text = iconText
                        textSize = 14f
                        setPadding(0, 0, (6 * density).toInt(), 0)
                    }
                    stepRow.addView(iconView)

                    if (!step.badge.isNullOrBlank()) {
                        val badgeView = TextView(itemView.context).apply {
                            text = step.badge
                            textSize = 11f
                            setTypeface(null, Typeface.BOLD)
                            setTextColor(Color.WHITE)
                            setPadding((7 * density).toInt(), (2 * density).toInt(), (7 * density).toInt(), (2 * density).toInt())
                            background = GradientDrawable().apply {
                                shape = GradientDrawable.RECTANGLE
                                cornerRadius = 8f * density
                                setColor(if (step.kind == StepKind.METRO) Color.parseColor("#0284C7") else primaryColor)
                            }
                            layoutParams = LinearLayout.LayoutParams(
                                LinearLayout.LayoutParams.WRAP_CONTENT,
                                LinearLayout.LayoutParams.WRAP_CONTENT
                            ).apply { marginEnd = (6 * density).toInt() }
                        }
                        stepRow.addView(badgeView)
                    }

                    val stepText = TextView(itemView.context).apply {
                        text = formatStepStopsBold(step.text)
                        setTextColor(ContextCompat.getColor(context, R.color.text_primary))
                        textSize = 13.5f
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

                val footnoteView = cardView.findViewById<TextView>(R.id.richCardFootnote)
                if (!card.footnote.isNullOrBlank()) {
                    val localizedFootnote = when (card.language) {
                        "ta" -> if (card.footnote == "Distances are straight-line estimates.") "தூரங்கள் நேர்கோட்டு மதிப்பீடுகள்." else card.footnote
                        "hi" -> if (card.footnote == "Distances are straight-line estimates.") "दूरियां सीधी रेखा के अनुमान हैं।" else card.footnote
                        else -> card.footnote
                    }
                    footnoteView.text = localizedFootnote
                    footnoteView.visibility = View.VISIBLE
                } else {
                    footnoteView.visibility = View.GONE
                }

                richContainer.addView(cardView)
            } else {
                richContainer.visibility = View.GONE
            }
        }
    }

    class TypingViewHolder(itemView: View) : RecyclerView.ViewHolder(itemView) {
        private val stageText: TextView = itemView.findViewById(R.id.typingStageText)
        fun bind(item: ChatMessage.TypingIndicator) {
            stageText.text = item.stageText
        }
    }
}

private fun formatStepStopsBold(raw: String): CharSequence {
    val sb = SpannableStringBuilder(raw)
    val stopPattern = Regex("""\b(?:at|to|from)\s+([A-Z][A-Za-z0-9\s,&'.-]+?)(?=\s+(?:and|or|in|via|for)\b|[.,]|$)""")
    for (m in stopPattern.findAll(raw)) {
        val g = m.groups[1] ?: continue
        sb.setSpan(StyleSpan(Typeface.BOLD), g.range.first, g.range.last + 1, Spanned.SPAN_EXCLUSIVE_EXCLUSIVE)
    }
    return sb
}

private fun formatSemmozhiText(raw: String, primaryColor: Int): CharSequence {
    if (raw.isBlank()) return raw

    val sb = SpannableStringBuilder()
    val lines = raw.split("\n")
    val numberedRegex = Regex("""^(\d+\.\s+[^(\n]+)""")
    val boldLabelRegex = Regex(
        """^((?:•\s*)?(?:Time budget|Transit tip|Recommended verified stops[^:]*|Timings|Entry Fee|How to Reach|Best Time):)""",
        RegexOption.IGNORE_CASE
    )

    lines.forEachIndexed { idx, originalLine ->
        val lineStart = sb.length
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

private data class CardLabels(
    val bestOption: String,
    val totalBuses: String,
    val estimatedTime: String,
    val estimatedFare: String,
    val finalWalk: String
)

private fun localizedCardLabels(language: String): CardLabels = when (language) {
    "ta" -> CardLabels(
        bestOption = "சிறந்த வழி",
        totalBuses = "மொத்த பேருந்துகள்",
        estimatedTime = "மதிப்பிடப்பட்ட நேரம் (தோராயம்)",
        estimatedFare = "மதிப்பிடப்பட்ட கட்டணம் (தோராயம்)",
        finalWalk = "இறுதி நடை தூரம்"
    )
    "hi" -> CardLabels(
        bestOption = "सर्वोत्तम विकल्प",
        totalBuses = "कुल बसें",
        estimatedTime = "अनुमानित समय (लगभग)",
        estimatedFare = "अनुमानित किराया (लगभग)",
        finalWalk = "अंतिम पैदल दूरी"
    )
    else -> CardLabels(
        bestOption = "Best option",
        totalBuses = "Total buses",
        estimatedTime = "Estimated time (approx.)",
        estimatedFare = "Estimated fare (approx.)",
        finalWalk = "Final walk distance"
    )
}
