package com.example.tourcompanion

import android.Manifest
import android.content.ActivityNotFoundException
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.os.Bundle
import android.speech.RecognizerIntent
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
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.launch
import java.util.Locale

class AskSemmozhiActivity : AppCompatActivity(), TextToSpeech.OnInitListener {

    private val viewModel: ChatViewModel by viewModels()

    private lateinit var semmozhiAvatarView: SemmozhiAvatarView
    private lateinit var chatStatusText: TextView
    private lateinit var speakerToggleButton: ImageButton
    private lateinit var langEnglishButton: TextView
    private lateinit var langTamilButton: TextView
    private lateinit var langHindiButton: TextView

    private lateinit var chatRecyclerView: RecyclerView
    private lateinit var chatAdapter: ChatAdapter

    private lateinit var starterChipsContainer: LinearLayout
    private lateinit var questionInput: EditText
    private lateinit var voiceButton: MaterialButton
    private lateinit var askSemmozhiButton: MaterialButton

    private lateinit var queryProcessor: QueryProcessor
    private var textToSpeech: TextToSpeech? = null
    private var ttsReady = false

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
            saathiView.setState(SaathiView.State.IDLE)
            if (result.resultCode == RESULT_OK) {
                val spoken = result.data
                    ?.getStringArrayListExtra(RecognizerIntent.EXTRA_RESULTS)
                    ?.firstOrNull()

                if (!spoken.isNullOrBlank()) {
                    questionInput.setText(spoken)
                    processQuestion()
                }
            }
        }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)

        QueryProcessor.clearSessionDestination()

        supportActionBar?.hide()
        setContentView(R.layout.activity_ask_semmozhi)
        EdgeToEdge.apply(this)

        queryProcessor = AppServices.queryProcessor(this)
        textToSpeech = TextToSpeech(this, this)

        bindViews()
        setupHeader()
        setupRecyclerView()
        setupInputBar()
        observeViewModel()

        // Handle initial query passed from Home or other activities
        val initialQuery = intent.getStringExtra("EXTRA_INITIAL_QUERY") ?: intent.getStringExtra("EXTRA_QUESTION")
        if (!initialQuery.isNullOrBlank()) {
            viewModel.handleInitialQuery(initialQuery, queryProcessor)
        }
    }

    private fun bindViews() {
        semmozhiAvatarView = findViewById(R.id.semmozhiAvatarView)
        chatStatusText = findViewById(R.id.chatStatusText)
        speakerToggleButton = findViewById(R.id.speakerToggleButton)
        langEnglishButton = findViewById(R.id.langEnglishButton)
        langTamilButton = findViewById(R.id.langTamilButton)
        langHindiButton = findViewById(R.id.langHindiButton)

        chatRecyclerView = findViewById(R.id.chatRecyclerView)
        starterChipsContainer = findViewById(R.id.starterChipsContainer)
        questionInput = findViewById(R.id.questionInput)
        voiceButton = findViewById(R.id.voiceButton)
        askSemmozhiButton = findViewById(R.id.askSemmozhiButton)
    }

    private fun setupHeader() {
        WindowCompat.getInsetsController(window, window.decorView).isAppearanceLightStatusBars = false

        val chatHeader = findViewById<View>(R.id.chatHeader)
        val basePadTop = chatHeader.paddingTop
        ViewCompat.setOnApplyWindowInsetsListener(chatHeader) { v, insets ->
            val statusBar = insets.getInsets(WindowInsetsCompat.Type.statusBars()).top
            v.updatePadding(top = basePadTop + statusBar + (8 * v.resources.displayMetrics.density).toInt())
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
        }

        // Language Segmented Control
        langEnglishButton.setOnClickListener { switchLanguage("en") }
        langTamilButton.setOnClickListener { switchLanguage("ta") }
        langHindiButton.setOnClickListener { switchLanguage("hi") }
    }

    private fun updateSpeakerIcon(enabled: Boolean) {
        speakerToggleButton.setImageResource(
            if (enabled) R.drawable.ic_volume_on else R.drawable.ic_volume_off
        )
    }

    private fun switchLanguage(lang: String) {
        viewModel.setLanguage(lang)
        updateLanguagePillUI(lang)
        updateStarterChips(lang)
        if (ttsReady && textToSpeech != null) {
            val loc = when (lang) {
                "ta" -> Locale("ta", "IN")
                "hi" -> Locale("hi", "IN")
                else -> Locale.ENGLISH
            }
            textToSpeech?.language = loc
        }
    }

    private fun updateLanguagePillUI(lang: String) {
        val activeBg = R.drawable.bg_segmented_thumb
        val activeText = ContextCompat.getColor(this, R.color.primary)
        val inactiveText = ContextCompat.getColor(this, R.color.white)

        langEnglishButton.background = if (lang == "en") ContextCompat.getDrawable(this, activeBg) else null
        langEnglishButton.setTextColor(if (lang == "en") activeText else inactiveText)

        langTamilButton.background = if (lang == "ta") ContextCompat.getDrawable(this, activeBg) else null
        langTamilButton.setTextColor(if (lang == "ta") activeText else inactiveText)

        langHindiButton.background = if (lang == "hi") ContextCompat.getDrawable(this, activeBg) else null
        langHindiButton.setTextColor(if (lang == "hi") activeText else inactiveText)
    }

    private fun updateStarterChips(lang: String) {
        starterChipsContainer.removeAllViews()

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
                "Phrases in Tamil"
            )
        }

        chips.forEach { chipText ->
            val button = MaterialButton(this, null, com.google.android.material.R.attr.materialButtonOutlinedStyle).apply {
                text = chipText
                setTextColor(ContextCompat.getColor(context, R.color.primary))
                strokeColor = ContextCompat.getColorStateList(context, R.color.stroke)
                strokeWidth = (1 * resources.displayMetrics.density).toInt()
                backgroundTintList = ContextCompat.getColorStateList(context, R.color.white)
                cornerRadius = (18 * resources.displayMetrics.density).toInt()
                textSize = 12f
                isAllCaps = false
                setOnClickListener {
                    questionInput.setText(chipText)
                    submitQuestion()
                }
            }
            val lp = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.WRAP_CONTENT,
                LinearLayout.LayoutParams.WRAP_CONTENT
            ).apply {
                setMargins(0, 0, (8 * resources.displayMetrics.density).toInt(), 0)
            }
            starterChipsContainer.addView(button, lp)
        }
    }

    private fun setupRecyclerView() {
        chatAdapter = ChatAdapter { semmozhiMsg ->
            viewModel.skipReveal(semmozhiMsg.id)
            textToSpeech?.stop()
        }

        chatRecyclerView.apply {
            layoutManager = LinearLayoutManager(this@AskSemmozhiActivity).apply {
                stackFromEnd = true
            }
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

        chatMessagesContainer.addOnLayoutChangeListener { _, _, _, _, _, _, _, _, _ ->
            scrollToBottom()
        }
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

        try {
            saathiView.setState(SaathiView.State.LISTENING)
            voiceResultLauncher.launch(intent)
        } catch (e: ActivityNotFoundException) {
            saathiView.setState(SaathiView.State.IDLE)
            Toast.makeText(this, R.string.voice_unavailable, Toast.LENGTH_LONG).show()
        }
    }

    private fun submitQuestion() {
        val query = questionInput.text.toString().trim()
        if (query.isBlank()) return

        questionInput.setText("")
        viewModel.sendQuery(query, queryProcessor)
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
                                    chatRecyclerView.smoothScrollToPosition(chatAdapter.itemCount - 1)
                                }
                            }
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
                        updateLanguagePillUI(lang)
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
                chatStatusText.text = "Online · ready to help"
                semmozhiAvatarView.setViseme(SemmozhiAvatarView.Viseme.REST)
            }
            ChatViewModel.UiState.LISTENING -> {
                chatStatusText.text = "Online · listening..."
            }
            ChatViewModel.UiState.THINKING -> {
                chatStatusText.text = "Online · thinking..."
                semmozhiAvatarView.setViseme(SemmozhiAvatarView.Viseme.REST)
            }
            ChatViewModel.UiState.SPEAKING -> {
                chatStatusText.text = "Online · speaking $langName"
                val lastSemmozhiMsg = viewModel.messages.value.lastOrNull { it is ChatMessage.SemmozhiText } as? ChatMessage.SemmozhiText
                if (lastSemmozhiMsg != null && viewModel.spokenReplies.value) {
                    speakAnswer(lastSemmozhiMsg)
                }
            }
        }
    }

    private fun speakAnswer(msg: ChatMessage.SemmozhiText) {
        if (!ttsReady || textToSpeech == null || !viewModel.spokenReplies.value) return

        val text = msg.text
        val lang = viewModel.language.value

        textToSpeech?.stop()

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            textToSpeech?.setOnUtteranceProgressListener(object : UtteranceProgressListener() {
                override fun onStart(utteranceId: String?) {}
                override fun onDone(utteranceId: String?) {
                    runOnUiThread {
                        viewModel.finishSpeechReveal(msg.id)
                    }
                }

                @Deprecated("Deprecated in Java")
                override fun onError(utteranceId: String?) {
                    runOnUiThread {
                        viewModel.finishSpeechReveal(msg.id)
                    }
                }

                override fun onRangeStart(utteranceId: String?, start: Int, end: Int, frame: Int) {
                    runOnUiThread {
                        viewModel.updateWordHighlight(msg.id, start, end)
                        if (start >= 0 && end <= text.length && start < end) {
                            val word = text.substring(start, end)
                            val viseme = VisemeMapper.mapWordToViseme(word, lang)
                            semmozhiAvatarView.setViseme(viseme)
                        }
                    }
                }
            })
            textToSpeech?.speak(text, TextToSpeech.QUEUE_FLUSH, null, msg.id)
        } else {
            textToSpeech?.setOnUtteranceProgressListener(object : UtteranceProgressListener() {
                override fun onStart(utteranceId: String?) {}
                override fun onDone(utteranceId: String?) {
                    runOnUiThread { viewModel.finishSpeechReveal(msg.id) }
                }
                @Deprecated("Deprecated in Java")
                override fun onError(utteranceId: String?) {
                    runOnUiThread { viewModel.finishSpeechReveal(msg.id) }
                }
            })
            textToSpeech?.speak(text, TextToSpeech.QUEUE_FLUSH, null, msg.id)
        }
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
        textToSpeech?.stop()
        super.onStop()
    }

    override fun onDestroy() {
        QueryProcessor.clearSessionDestination()
        textToSpeech?.stop()
        textToSpeech?.shutdown()
        super.onDestroy()
    }
}
