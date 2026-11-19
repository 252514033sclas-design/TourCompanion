package com.example.tourcompanion

import android.Manifest
import android.content.ActivityNotFoundException
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Bundle
import android.speech.RecognizerIntent
import android.view.inputmethod.EditorInfo
import android.view.inputmethod.InputMethodManager
import android.widget.Button
import android.widget.EditText
import android.widget.TextView
import android.widget.Toast
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AppCompatActivity
import androidx.core.content.ContextCompat
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.launch
import java.util.Locale

class AskSemmozhiActivity : AppCompatActivity() {

    private lateinit var questionInput: EditText
    private lateinit var askButton: Button
    private lateinit var voiceButton: Button
    private lateinit var answerText: TextView
    private lateinit var saathiView: SaathiView

    private lateinit var speaker: Speaker
    private lateinit var repository: AnswerRepository
    private lateinit var locationProvider: AppLocationManager
    private var pendingQuestion: String? = null

    private val locationPermissionLauncher =
        registerForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) { permissions ->
            val question = pendingQuestion
            pendingQuestion = null
            if (question.isNullOrBlank()) return@registerForActivityResult

            val granted = permissions[Manifest.permission.ACCESS_FINE_LOCATION] == true ||
                permissions[Manifest.permission.ACCESS_COARSE_LOCATION] == true

            val coords = if (granted) locationProvider.getLastKnownCoordinates() else null
            executeQuestionAnswer(question, coords?.first, coords?.second)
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
                    questionInput.setSelection(spoken.length)
                }
            }
        }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)

        supportActionBar?.hide()
        setContentView(R.layout.activity_ask_semmozhi)
        EdgeToEdge.apply(this)

        questionInput = findViewById(R.id.askQuestionInput)
        askButton = findViewById(R.id.askSemmozhiButton)
        voiceButton = findViewById(R.id.askVoiceButton)
        answerText = findViewById(R.id.askAnswerText)
        saathiView = findViewById(R.id.saathiViewAsk)

        findViewById<Button>(R.id.backAskButton).setOnClickListener { finish() }

        repository = AnswerRepository(this)
        speaker = Speaker(this, saathiView)
        locationProvider = AppServices.locationProvider(this)

        askButton.setOnClickListener { processQuestion() }

        voiceButton.setOnClickListener {
            if (ContextCompat.checkSelfPermission(this, Manifest.permission.RECORD_AUDIO) !=
                PackageManager.PERMISSION_GRANTED
            ) {
                microphonePermissionLauncher.launch(Manifest.permission.RECORD_AUDIO)
            } else {
                startVoiceInput()
            }
        }

        questionInput.setOnEditorActionListener { _, actionId, _ ->
            if (actionId == EditorInfo.IME_ACTION_SEND ||
                actionId == EditorInfo.IME_ACTION_DONE ||
                actionId == EditorInfo.IME_ACTION_GO
            ) {
                if (askButton.isEnabled) {
                    processQuestion()
                }
                true
            } else {
                false
            }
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

    private fun processQuestion() {
        if (!askButton.isEnabled) {
            return
        }

        val question = questionInput.text.toString().trim()

        if (question.isEmpty()) {
            answerText.text = getString(R.string.type_question_first)
            return
        }

        speaker.stop()

        val imm = getSystemService(INPUT_METHOD_SERVICE) as InputMethodManager
        imm.hideSoftInputFromWindow(questionInput.windowToken, 0)

        val classification = QueryProcessor.classifyTravelIntent(question)
        val needsLocation = classification.intent == TravelIntent.TRANSPORT_NEARBY ||
            classification.intent == TravelIntent.NEARBY_ATTRACTIONS ||
            classification.intent == TravelIntent.DISTANCE_DIRECTIONS

        val coords = if (needsLocation && locationProvider.hasLocationPermission()) {
            locationProvider.getLastKnownCoordinates()
        } else {
            null
        }

        executeQuestionAnswer(question, coords?.first, coords?.second)
    }

    private fun executeQuestionAnswer(question: String, userLat: Double?, userLon: Double?) {
        answerText.text = getString(R.string.thinking)
        askButton.isEnabled = false
        voiceButton.isEnabled = false
        saathiView.setState(SaathiView.State.THINKING)

        lifecycleScope.launch {
            try {
                val answer = repository.answer(question, userLat, userLon)
                answerText.text = answer.text
                questionInput.setText("")
                if (!speaker.speak(answer.text)) {
                    saathiView.setState(SaathiView.State.IDLE)
                }
            } catch (e: Exception) {
                val fallback = getString(R.string.no_answer)
                answerText.text = fallback
                if (!speaker.speak(fallback)) {
                    saathiView.setState(SaathiView.State.IDLE)
                }
            } finally {
                if (saathiView.state == SaathiView.State.THINKING && !Prefs.voiceEnabled(this@AskSemmozhiActivity)) {
                    saathiView.setState(SaathiView.State.IDLE)
                }
                askButton.isEnabled = true
                voiceButton.isEnabled = true
            }
        }
    }

    override fun onStop() {
        if (saathiView.state == SaathiView.State.LISTENING) {
            saathiView.setState(SaathiView.State.IDLE)
        }
        speaker.stop()
        super.onStop()
    }

    override fun onDestroy() {
        speaker.shutdown()
        super.onDestroy()
    }
}
