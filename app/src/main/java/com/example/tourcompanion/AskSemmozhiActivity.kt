package com.example.tourcompanion

import android.Manifest
import android.animation.ObjectAnimator
import android.animation.PropertyValuesHolder
import android.animation.ValueAnimator
import android.content.ActivityNotFoundException
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.os.Bundle
import android.speech.RecognizerIntent
import android.speech.SpeechRecognizer
import android.speech.tts.TextToSpeech
import android.speech.tts.UtteranceProgressListener
import android.text.Editable
import android.text.TextWatcher
import android.view.View
import android.widget.EditText
import android.widget.ImageButton
import android.widget.LinearLayout
import android.widget.TextView
import android.widget.Toast
import androidx.activity.result.contract.ActivityResultContracts
import androidx.activity.viewModels
import androidx.appcompat.app.AlertDialog
import androidx.appcompat.app.AppCompatActivity
import androidx.core.content.ContextCompat
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.updatePadding
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.lifecycleScope
import androidx.lifecycle.repeatOnLifecycle
import androidx.recyclerview.widget.LinearLayoutManager
import androidx.recyclerview.widget.RecyclerView
import com.google.android.material.button.MaterialButton
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.launch
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONObject
import java.util.Locale
import java.util.concurrent.TimeUnit

class AskSemmozhiActivity : AppCompatActivity(), TextToSpeech.OnInitListener {

    private val viewModel: ChatViewModel by viewModels()

    private lateinit var semmozhiAvatarView: SemmozhiAvatarView
    private lateinit var chatStatusText: TextView
    private lateinit var speakerToggleButton: ImageButton

    private lateinit var chatRecyclerView: RecyclerView
    private lateinit var chatAdapter: ChatAdapter

    private lateinit var starterChipsContainer: LinearLayout
    private lateinit var starterChipsScroll: View
    private lateinit var questionInput: EditText
    private lateinit var voiceButton: MaterialButton
    private lateinit var askSemmozhiButton: MaterialButton

    private lateinit var answerRepository: AnswerRepository
    private var textToSpeech: TextToSpeech? = null
    private var nameSpeaker: NameSpeaker? = null
    private var ttsReady = false
    private var micPulseAnimator: ObjectAnimator? = null
    private var isKeyboardOpen = false
    private var pendingGpsQuery: String? = null

    private val locationPermissionLauncher =
        registerForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) { permissions ->
            val granted = permissions[Manifest.permission.ACCESS_FINE_LOCATION] == true ||
                permissions[Manifest.permission.ACCESS_COARSE_LOCATION] == true
            val q = pendingGpsQuery
            pendingGpsQuery = null
            if (granted && !q.isNullOrBlank()) {
                viewModel.sendQuery(q, answerRepository)
            } else if (!q.isNullOrBlank()) {
                showOriginFallbackPrompt(q)
            }
        }

    private val microphonePermissionLauncher =
        registerForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
            if (granted) {
                startVoiceInput()
            } else {
                Toast.makeText(this, R.string.mic_permission_needed, Toast.LENGTH_SHORT).show()
            }
        }

    private val voiceResultLauncher =
        registerForActivityResult(ActivityResultContracts.StartActivityForResult()) { result ->
            viewModel.setUiState(ChatViewModel.UiState.IDLE)
            if (result.resultCode == RESULT_OK) {
                val spoken = result.data
                    ?.getStringArrayListExtra(RecognizerIntent.EXTRA_RESULTS)
                    ?.firstOrNull()

                if (!spoken.isNullOrBlank()) {
                    questionInput.setText(spoken)
                    submitQuestion()
                }
            }
        }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)

        QueryProcessor.clearSessionDestination()

        supportActionBar?.hide()
        setContentView(R.layout.activity_ask_semmozhi)
        EdgeToEdge.apply(this)

        answerRepository = AnswerRepository(this)
        textToSpeech = TextToSpeech(this, this)
        nameSpeaker = NameSpeaker(this)

        bindViews()
        setupHeader()
        setupRecyclerView()
        setupInputBar()
        observeViewModel()

        // Handle saved exchange or initial query passed from Home or other activities
        val savedQuery = intent.getStringExtra("EXTRA_SAVED_QUERY")
        val savedAnswer = intent.getStringExtra("EXTRA_SAVED_ANSWER")
        if (!savedQuery.isNullOrBlank() && !savedAnswer.isNullOrBlank()) {
            viewModel.showSavedExchange(savedQuery, savedAnswer)
        } else {
            val initialQuery = intent.getStringExtra("EXTRA_INITIAL_QUERY") ?: intent.getStringExtra("EXTRA_QUESTION")
            if (!initialQuery.isNullOrBlank()) {
                viewModel.handleInitialQuery(initialQuery, answerRepository)
            }
        }
    }

    private fun bindViews() {
        semmozhiAvatarView = findViewById(R.id.semmozhiAvatarView)
        chatStatusText = findViewById(R.id.chatStatusText)
        speakerToggleButton = findViewById(R.id.speakerToggleButton)

        chatRecyclerView = findViewById(R.id.chatRecyclerView)
        starterChipsContainer = findViewById(R.id.starterChipsContainer)
        starterChipsScroll = findViewById(R.id.starterChipsScroll)
        questionInput = findViewById(R.id.questionInput)
        voiceButton = findViewById(R.id.voiceButton)
        askSemmozhiButton = findViewById(R.id.askSemmozhiButton)
    }

    private fun setupHeader() {
        WindowCompat.getInsetsController(window, window.decorView).isAppearanceLightStatusBars = false

        // Observe IME open/close without overriding EdgeToEdge's root/header inset listener
        ViewCompat.setOnApplyWindowInsetsListener(chatRecyclerView) { _, insets ->
            val imeOpen = insets.isVisible(WindowInsetsCompat.Type.ime())
            if (imeOpen != isKeyboardOpen) {
                isKeyboardOpen = imeOpen
                starterChipsScroll.animate().cancel()
                if (imeOpen) {
                    starterChipsScroll.visibility = View.GONE
                    chatRecyclerView.post {
                        chatRecyclerView.requestLayout()
                        if (chatAdapter.itemCount > 0) {
                            chatRecyclerView.scrollToPosition(chatAdapter.itemCount - 1)
                        }
                    }
                } else {
                    refreshChipsVisibility()
                    chatRecyclerView.post { chatRecyclerView.requestLayout() }
                }
            }
            insets
        }

        findViewById<View>(R.id.backAskButton).setOnClickListener { finish() }

        semmozhiAvatarView.startIdle()

        // Spoken replies toggle
        val spokenOn = Prefs.voiceEnabled(this)
        viewModel.setSpokenReplies(spokenOn)
        updateSpeakerIcon(spokenOn)

        speakerToggleButton.setOnClickListener {
            val newState = !viewModel.spokenReplies.value
            viewModel.setSpokenReplies(newState)
            Prefs.setVoiceEnabled(this, newState)
            updateSpeakerIcon(newState)
            if (!newState) {
                nameSpeaker?.stop()
            }
        }
    }

    private fun updateSpeakerIcon(enabled: Boolean) {
        speakerToggleButton.setImageResource(
            if (enabled) R.drawable.ic_volume_on else R.drawable.ic_volume_off
        )
    }

    private fun updateStarterChips(lang: String) {
        val chips = when (lang) {
            "ta" -> listOf(
                "குடிநீர் பாதுகாப்பானதா?",
                "டாக்ஸி எப்படி பிடிப்பது?",
                "அருகிலுள்ள மருத்துவமனை",
                "தமிழில் பயனுள்ள சொற்கள்"
            )
            "hi" -> listOf(
                "क्या पीने का पानी सुरक्षित है?",
                "टैक्सी कैसे मिलेगी?",
                "निकटतम अस्पताल",
                "तमिल में उपयोगी वाक्य"
            )
            else -> listOf(
                "Is the tap water safe?",
                "How do I get a taxi?",
                "Nearest hospital",
                "Bus to Marina Beach"
            )
        }
        renderWrappingChips(chips)
    }

    private fun renderWrappingChips(chips: List<String>, onChipTap: ((String) -> Unit)? = null) {
        starterChipsContainer.removeAllViews()
        if (chips.isEmpty()) {
            starterChipsScroll.visibility = View.GONE
            return
        }
        val density = resources.displayMetrics.density
        val padH = (12 * density).toInt()
        val padV = (4 * density).toInt()
        val chipMarginEnd = (6 * density).toInt()
        val containerWidth = starterChipsContainer.width
            .takeIf { it > 0 }
            ?: (resources.displayMetrics.widthPixels - (28 * density).toInt())
        val availableWidth = containerWidth.coerceAtLeast((220 * density).toInt())
        var currentRow = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            layoutParams = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT,
                LinearLayout.LayoutParams.WRAP_CONTENT
            ).apply { bottomMargin = (4 * density).toInt() }
        }
        starterChipsContainer.addView(currentRow)
        var currentRowWidth = 0

        chips.forEach { chipText ->
            val button = MaterialButton(this, null, com.google.android.material.R.attr.materialButtonOutlinedStyle).apply {
                text = chipText
                isSingleLine = true
                maxLines = 1
                setTextColor(ContextCompat.getColor(context, R.color.primary))
                strokeColor = ContextCompat.getColorStateList(context, R.color.stroke)
                strokeWidth = (1 * density).toInt()
                backgroundTintList = ContextCompat.getColorStateList(context, R.color.white)
                cornerRadius = (18 * density).toInt()
                textSize = 12f
                minHeight = (36 * density).toInt()
                minWidth = 0
                minimumWidth = 0
                setPadding(padH, padV, padH, padV)
                isAllCaps = false
                setOnClickListener {
                    if (onChipTap != null) {
                        onChipTap(chipText)
                    } else {
                        questionInput.setText(chipText)
                        submitQuestion()
                    }
                }
            }
            val estimatedChipWidth = (button.paint.measureText(chipText) + padH * 2 + chipMarginEnd + 12 * density).toInt()
            if (currentRowWidth > 0 && currentRowWidth + estimatedChipWidth > availableWidth) {
                currentRow = LinearLayout(this).apply {
                    orientation = LinearLayout.HORIZONTAL
                    layoutParams = LinearLayout.LayoutParams(
                        LinearLayout.LayoutParams.MATCH_PARENT,
                        LinearLayout.LayoutParams.WRAP_CONTENT
                    ).apply { bottomMargin = (4 * density).toInt() }
                }
                starterChipsContainer.addView(currentRow)
                currentRowWidth = 0
            }
            val lp = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.WRAP_CONTENT,
                LinearLayout.LayoutParams.WRAP_CONTENT
            ).apply {
                setMargins(0, 0, chipMarginEnd, 0)
            }
            currentRow.addView(button, lp)
            currentRowWidth += estimatedChipWidth
        }
        refreshChipsVisibility()
    }

    private fun refreshChipsVisibility() {
        if (isKeyboardOpen) {
            starterChipsScroll.visibility = View.GONE
            return
        }
        val hasChildren = starterChipsContainer.childCount > 0
        starterChipsScroll.visibility = if (hasChildren) View.VISIBLE else View.GONE
    }

    private fun setupRecyclerView() {
        chatAdapter = ChatAdapter(
            onBubbleClick = { semmozhiMsg ->
                viewModel.skipReveal(semmozhiMsg.id)
                nameSpeaker?.stop()
            },
            onRetryClick = { retryQuery ->
                viewModel.sendQuery(retryQuery, answerRepository)
            }
        )

        chatRecyclerView.apply {
            layoutManager = LinearLayoutManager(this@AskSemmozhiActivity).apply {
                stackFromEnd = true
            }
            itemAnimator = null
            adapter = chatAdapter
        }
    }

    private fun setupInputBar() {
        askSemmozhiButton.isEnabled = false

        questionInput.addTextChangedListener(object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) {}
            override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) {
                askSemmozhiButton.isEnabled = !s.isNullOrBlank()
            }
            override fun afterTextChanged(s: Editable?) {}
        })

        askSemmozhiButton.setOnClickListener {
            submitQuestion()
        }

        voiceButton.setOnClickListener {
            if (ContextCompat.checkSelfPermission(this, Manifest.permission.RECORD_AUDIO) !=
                PackageManager.PERMISSION_GRANTED
            ) {
                microphonePermissionLauncher.launch(Manifest.permission.RECORD_AUDIO)
            } else {
                startVoiceInput()
            }
        }
    }

    private fun submitQuestion() {
        val query = questionInput.text.toString().trim()
        if (query.isBlank()) return

        nameSpeaker?.stop()
        questionInput.setText("")
        saveRecentQuery(query)

        val needsGps = Regex("\\b(near me|nearby|near my location|nearest bus|nearest metro|nearest stop)\\b", RegexOption.IGNORE_CASE)
            .containsMatchIn(query)
        val hasFine = ContextCompat.checkSelfPermission(this, Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED
        val hasCoarse = ContextCompat.checkSelfPermission(this, Manifest.permission.ACCESS_COARSE_LOCATION) == PackageManager.PERMISSION_GRANTED
        if (needsGps && !hasFine && !hasCoarse) {
            pendingGpsQuery = query
            AlertDialog.Builder(this)
                .setTitle("Location for nearby stops")
                .setMessage("Semmozhi uses your location to find the nearest bus stop or metro station. It is never shared.")
                .setPositiveButton("Allow") { _, _ ->
                    locationPermissionLauncher.launch(
                        arrayOf(Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION)
                    )
                }
                .setNegativeButton("Choose starting point") { _, _ ->
                    val q = pendingGpsQuery
                    pendingGpsQuery = null
                    if (q != null) showOriginFallbackPrompt(q)
                }
                .show()
            return
        }

        viewModel.sendQuery(query, answerRepository)
    }

    private fun showOriginFallbackPrompt(originalQuery: String) {
        Toast.makeText(this, "Where are you starting from? Tap a hub below.", Toast.LENGTH_SHORT).show()
        val origins = listOf("Chennai Central", "Egmore", "CMBT", "Airport", "T. Nagar")
        renderWrappingChips(origins) { hub ->
            val combined = if (originalQuery.contains("near", ignoreCase = true)) {
                "Places near $hub"
            } else {
                "$originalQuery from $hub"
            }
            viewModel.sendQuery(combined, answerRepository, originHint = hub)
        }
    }

    private fun showOriginHubChipsForDestination(destination: String) {
        val chips = listOf(
            "Chennai Central",
            "Egmore",
            "CMBT",
            "Airport",
            "T. Nagar",
            "Use my location (GPS)"
        )
        renderWrappingChips(chips) { choice ->
            if (choice == "Use my location (GPS)") {
                val gpsQuery = "Bus or metro to $destination from my current location"
                val hasFine = ContextCompat.checkSelfPermission(this, Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED
                val hasCoarse = ContextCompat.checkSelfPermission(this, Manifest.permission.ACCESS_COARSE_LOCATION) == PackageManager.PERMISSION_GRANTED
                if (hasFine || hasCoarse) {
                    viewModel.sendQuery(gpsQuery, answerRepository)
                } else {
                    pendingGpsQuery = gpsQuery
                    AlertDialog.Builder(this)
                        .setTitle("Location for nearby stops")
                        .setMessage("Semmozhi uses your location to find the nearest bus stop or metro station. It is never shared.")
                        .setPositiveButton("Allow") { _, _ ->
                            locationPermissionLauncher.launch(
                                arrayOf(Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION)
                            )
                        }
                        .setNegativeButton("Choose starting point") { _, _ ->
                            pendingGpsQuery = null
                            showOriginHubChipsForDestination(destination)
                        }
                        .show()
                }
            } else {
                viewModel.sendQuery("Bus or metro from $choice to $destination", answerRepository, originHint = choice)
            }
        }
    }

    private fun saveRecentQuery(query: String, answer: String = "") {
        val prefs = getSharedPreferences("tour_prefs", MODE_PRIVATE)
        val existing = prefs.getString("tc_recent_queries", "")?.split("\n")?.filter { it.isNotBlank() } ?: emptyList()
        val updated = (listOf(query) + existing.filterNot { it.equals(query, ignoreCase = true) }).take(3)
        val editor = prefs.edit().putString("tc_recent_queries", updated.joinToString("\n"))

        if (answer.isNotBlank()) {
            val answersJson = runCatching {
                JSONObject(prefs.getString("tc_recent_answers", "{}") ?: "{}")
            }.getOrDefault(JSONObject())
            answersJson.put(query, answer)
            editor.putString("tc_recent_answers", answersJson.toString())
        }
        editor.apply()

        val userId = Session.userId(this)
        val authToken = Session.authToken(this)
        if (Session.isLoggedIn(this) && userId > 0L && authToken.isNotBlank()) {
            lifecycleScope.launch(Dispatchers.IO) {
                runCatching {
                    val client = OkHttpClient.Builder()
                        .connectTimeout(5, TimeUnit.SECONDS)
                        .readTimeout(5, TimeUnit.SECONDS)
                        .build()
                    val body = JSONObject()
                        .put("user_id", userId)
                        .put("question", query)
                        .put("answer", answer)
                        .toString()
                        .toRequestBody("application/json; charset=utf-8".toMediaType())
                    val req = Request.Builder()
                        .url(AppConfig.RECENT_QUERIES_URL)
                        .header("Authorization", "Bearer $authToken")
                        .post(body)
                        .build()
                    client.newCall(req).execute().close()
                }
            }
        }
    }

    private fun observeViewModel() {
        lifecycleScope.launch {
            repeatOnLifecycle(Lifecycle.State.STARTED) {
                launch {
                    viewModel.messages.collectLatest { list ->
                        if (list.isEmpty()) {
                            // Add Welcome bubble
                            val name = Session.userName(this@AskSemmozhiActivity).trim().substringBefore(' ')
                            val welcomeName = if (Session.isLoggedIn(this@AskSemmozhiActivity) && name.isNotEmpty()) name else "Traveller"
                            val welcomeText = "Vanakkam $welcomeName! I'm Semmozhi, your travel buddy. Ask me about places, transport or safety."
                            val welcomeMsg = ChatMessage.SemmozhiText("welcome", welcomeText)
                            chatAdapter.submitList(listOf(welcomeMsg))
                        } else {
                            chatAdapter.submitList(list) {
                                chatRecyclerView.post {
                                    if (chatAdapter.itemCount > 0) {
                                        chatRecyclerView.scrollToPosition(chatAdapter.itemCount - 1)
                                    }
                                }
                            }
                            val pendingDest = viewModel.pendingOriginDestination.value
                            val lastReply = list.lastOrNull { it is ChatMessage.SemmozhiText } as? ChatMessage.SemmozhiText
                            if (lastReply != null && !lastReply.isRevealing && lastReply.id != "welcome" && lastReply.text.isNotBlank()) {
                                val lastUser = list.lastOrNull { it is ChatMessage.UserText } as? ChatMessage.UserText
                                if (lastUser != null && lastUser.text.isNotBlank()) {
                                    saveRecentQuery(lastUser.text, lastReply.text)
                                }
                            }
                            if (!pendingDest.isNullOrBlank()) {
                                showOriginHubChipsForDestination(pendingDest)
                            } else if (lastReply != null && !lastReply.isRevealing) {
                                renderWrappingChips(lastReply.followUpChips)
                            } else if (list.any { it is ChatMessage.UserText }) {
                                renderWrappingChips(emptyList())
                            }
                        }
                    }
                }

                launch {
                    viewModel.pendingOriginDestination.collectLatest { pendingDest ->
                        if (!pendingDest.isNullOrBlank()) {
                            showOriginHubChipsForDestination(pendingDest)
                        }
                    }
                }

                launch {
                    viewModel.uiState.collectLatest { state ->
                        updateUiState(state)
                    }
                }

                launch {
                    viewModel.language.collectLatest { lang ->
                        updateStarterChips(lang)
                    }
                }
            }
        }
    }

    private fun updateUiState(state: ChatViewModel.UiState) {
        val langName = when (viewModel.language.value) {
            "ta" -> "Tamil"
            "hi" -> "Hindi"
            else -> "English"
        }

        when (state) {
            ChatViewModel.UiState.IDLE -> {
                stopMicPulse()
                chatStatusText.text = "Online · ready to help"
                semmozhiAvatarView.setViseme(SemmozhiAvatarView.Viseme.REST)
            }
            ChatViewModel.UiState.LISTENING -> {
                startMicPulse()
                chatStatusText.text = "Online · listening..."
            }
            ChatViewModel.UiState.THINKING -> {
                stopMicPulse()
                chatStatusText.text = "Online · thinking..."
                semmozhiAvatarView.setViseme(SemmozhiAvatarView.Viseme.REST)
            }
            ChatViewModel.UiState.SPEAKING -> {
                stopMicPulse()
                chatStatusText.text = "Online · speaking $langName"
                val lastSemmozhiMsg = viewModel.messages.value.lastOrNull { it is ChatMessage.SemmozhiText } as? ChatMessage.SemmozhiText
                if (lastSemmozhiMsg != null && viewModel.spokenReplies.value) {
                    speakAnswer(lastSemmozhiMsg)
                }
            }
        }
    }

    private fun startMicPulse() {
        voiceButton.contentDescription = "Listening for voice input"
        if (micPulseAnimator == null) {
            micPulseAnimator = ObjectAnimator.ofPropertyValuesHolder(
                voiceButton,
                PropertyValuesHolder.ofFloat(View.SCALE_X, 1f, 1.14f),
                PropertyValuesHolder.ofFloat(View.SCALE_Y, 1f, 1.14f)
            ).apply {
                duration = 550
                repeatCount = ValueAnimator.INFINITE
                repeatMode = ValueAnimator.REVERSE
            }
        }
        micPulseAnimator?.start()
    }

    private fun stopMicPulse() {
        voiceButton.contentDescription = "Voice Input"
        micPulseAnimator?.cancel()
        voiceButton.scaleX = 1f
        voiceButton.scaleY = 1f
    }

    private fun speakAnswer(msg: ChatMessage.SemmozhiText) {
        val tts = textToSpeech
        if (!ttsReady || tts == null || !viewModel.spokenReplies.value) return

        val lang = viewModel.language.value
        nameSpeaker?.speak(
            mainTts = tts,
            text = msg.text,
            languageCode = lang,
            callback = object : NameSpeaker.Callback {
                override fun onWordRange(displayStart: Int, displayEnd: Int) {
                    viewModel.updateWordHighlight(msg.id, displayStart, displayEnd)
                }

                override fun onViseme(viseme: SemmozhiAvatarView.Viseme) {
                    semmozhiAvatarView.setViseme(viseme)
                }

                override fun onDone() {
                    viewModel.finishSpeechReveal(msg.id)
                }

                override fun onError() {
                    viewModel.finishSpeechReveal(msg.id)
                }
            }
        )
    }

    private fun startVoiceInput() {
        val intent = Intent(RecognizerIntent.ACTION_RECOGNIZE_SPEECH).apply {
            putExtra(
                RecognizerIntent.EXTRA_LANGUAGE_MODEL,
                RecognizerIntent.LANGUAGE_MODEL_FREE_FORM
            )
            putExtra(RecognizerIntent.EXTRA_LANGUAGE, Locale.getDefault().toLanguageTag())
            putExtra(RecognizerIntent.EXTRA_PROMPT, getString(R.string.voice_prompt))
        }

        if (!SpeechRecognizer.isRecognitionAvailable(this) && intent.resolveActivity(packageManager) == null) {
            viewModel.setUiState(ChatViewModel.UiState.IDLE)
            Toast.makeText(this, R.string.voice_unavailable, Toast.LENGTH_LONG).show()
            return
        }

        try {
            viewModel.setUiState(ChatViewModel.UiState.LISTENING)
            voiceResultLauncher.launch(intent)
        } catch (e: ActivityNotFoundException) {
            viewModel.setUiState(ChatViewModel.UiState.IDLE)
            Toast.makeText(this, R.string.voice_unavailable, Toast.LENGTH_LONG).show()
        }
    }

    override fun onInit(status: Int) {
        if (status == TextToSpeech.SUCCESS) {
            ttsReady = true
            textToSpeech?.language = Locale.ENGLISH
            textToSpeech?.setSpeechRate(0.95f)
        }
    }

    override fun onStop() {
        nameSpeaker?.stop()
        textToSpeech?.stop()
        super.onStop()
    }

    override fun onDestroy() {
        QueryProcessor.clearSessionDestination()
        nameSpeaker?.shutdown()
        textToSpeech?.stop()
        textToSpeech?.shutdown()
        super.onDestroy()
    }
}
