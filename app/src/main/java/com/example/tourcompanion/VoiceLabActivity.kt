package com.example.tourcompanion

import android.content.Intent
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.speech.tts.TextToSpeech
import android.speech.tts.Voice
import android.text.Editable
import android.text.TextWatcher
import android.view.LayoutInflater
import android.view.View
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.RadioButton
import android.widget.TextView
import android.widget.Toast
import androidx.appcompat.app.AppCompatActivity
import androidx.core.content.ContextCompat
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.updatePadding
import com.google.android.material.button.MaterialButton
import com.google.android.material.slider.Slider
import java.util.Locale

class VoiceLabActivity : AppCompatActivity(), TextToSpeech.OnInitListener {

    private lateinit var tabEnglish: TextView
    private lateinit var tabTamil: TextView
    private lateinit var tabHindi: TextView

    private lateinit var voiceListContainer: LinearLayout
    private lateinit var helpCardContainer: View

    private lateinit var pitchLabel: TextView
    private lateinit var rateLabel: TextView
    private lateinit var sliderPitch: Slider
    private lateinit var sliderRate: Slider

    private lateinit var btnTestVoice: MaterialButton
    private lateinit var btnUseVoice: MaterialButton
    private lateinit var btnResetDefault: MaterialButton

    private lateinit var inputNameRespelling: EditText
    private lateinit var btnTestRespelling: MaterialButton
    private lateinit var textNameSource: TextView
    private lateinit var switchUseTamilForName: com.google.android.material.switchmaterial.SwitchMaterial

    private var textToSpeech: TextToSpeech? = null
    private var nameSpeaker: NameSpeaker? = null
    private var ttsReady = false
    private var currentLangCode = "en"
    private var selectedVoiceName: String? = null

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)

        supportActionBar?.hide()
        setContentView(R.layout.activity_voice_lab)
        EdgeToEdge.apply(this)

        textToSpeech = TextToSpeech(this, this)
        nameSpeaker = NameSpeaker(this)

        bindViews()
        setupHeader()
        setupSliders()
        setupAdvancedSection()
    }

    private fun bindViews() {
        tabEnglish = findViewById(R.id.tabEnglish)
        tabTamil = findViewById(R.id.tabTamil)
        tabHindi = findViewById(R.id.tabHindi)

        voiceListContainer = findViewById(R.id.voiceListContainer)
        helpCardContainer = findViewById(R.id.helpCardContainer)

        pitchLabel = findViewById(R.id.pitchLabel)
        rateLabel = findViewById(R.id.rateLabel)
        sliderPitch = findViewById(R.id.sliderPitch)
        sliderRate = findViewById(R.id.sliderRate)

        btnTestVoice = findViewById(R.id.btnTestVoice)
        btnUseVoice = findViewById(R.id.btnUseVoice)
        btnResetDefault = findViewById(R.id.btnResetDefault)

        inputNameRespelling = findViewById(R.id.inputNameRespelling)
        btnTestRespelling = findViewById(R.id.btnTestRespelling)
        textNameSource = findViewById(R.id.textNameSource)
        switchUseTamilForName = findViewById(R.id.switchUseTamilForName)
    }

    private fun setupHeader() {
        WindowCompat.getInsetsController(window, window.decorView).isAppearanceLightStatusBars = false

        val header = findViewById<View>(R.id.voiceLabHeader)
        val basePadTop = header.paddingTop
        ViewCompat.setOnApplyWindowInsetsListener(header) { v, insets ->
            val statusBar = insets.getInsets(WindowInsetsCompat.Type.statusBars()).top
            v.updatePadding(top = basePadTop + statusBar)
            insets
        }

        findViewById<View>(R.id.backVoiceLabButton).setOnClickListener { finish() }

        tabEnglish.setOnClickListener { switchLanguage("en") }
        tabTamil.setOnClickListener { switchLanguage("ta") }
        tabHindi.setOnClickListener { switchLanguage("hi") }

        findViewById<View>(R.id.btnOpenTtsSettings).setOnClickListener {
            openTtsSettings()
        }
    }

    private fun setupSliders() {
        sliderPitch.addOnChangeListener { _, value, _ ->
            pitchLabel.text = String.format(Locale.US, "Pitch: %.2fx", value)
        }

        sliderRate.addOnChangeListener { _, value, _ ->
            rateLabel.text = String.format(Locale.US, "Speech Speed: %.2fx", value)
        }

        btnTestVoice.setOnClickListener {
            testCurrentVoice()
        }

        btnUseVoice.setOnClickListener {
            VoicePrefs.setVoiceName(this, currentLangCode, selectedVoiceName)
            VoicePrefs.setPitch(this, currentLangCode, sliderPitch.value)
            VoicePrefs.setRate(this, currentLangCode, sliderRate.value)
            Toast.makeText(this, "Voice settings saved for $currentLangCode", Toast.LENGTH_SHORT).show()
        }

        btnResetDefault.setOnClickListener {
            VoicePrefs.resetToDefaults(this, currentLangCode)
            loadLanguageConfig(currentLangCode)
            Toast.makeText(this, "Reset to defaults", Toast.LENGTH_SHORT).show()
        }
    }

    private fun setupAdvancedSection() {
        switchUseTamilForName.isChecked = VoicePrefs.isUseTamilForName(this)
        updateNameSourceLabel()

        switchUseTamilForName.setOnCheckedChangeListener { _, isChecked ->
            VoicePrefs.setUseTamilForName(this, isChecked)
            updateNameSourceLabel()
        }

        inputNameRespelling.addTextChangedListener(object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) {}
            override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) {
                val text = s?.toString()?.trim() ?: ""
                VoicePrefs.setSemmozhiRespelling(this@VoiceLabActivity, currentLangCode, text)
            }
            override fun afterTextChanged(s: Editable?) {}
        })

        btnTestRespelling.setOnClickListener {
            speakWithNameSpeaker("Vanakkam! I'm Semmozhi, your travel companion.")
        }
    }

    private fun updateNameSourceLabel() {
        val source = nameSpeaker?.currentSource() ?: NameVoiceSource.FALLBACK
        textNameSource.text = "Source: ${source.label}"
    }

    private fun speakWithNameSpeaker(text: String) {
        val tts = textToSpeech
        if (!ttsReady || tts == null) {
            Toast.makeText(this, "TTS is still initializing...", Toast.LENGTH_SHORT).show()
            return
        }
        val locale = when (currentLangCode) {
            "ta" -> Locale("ta", "IN")
            "hi" -> Locale("hi", "IN")
            else -> Locale.ENGLISH
        }
        tts.language = locale
        if (selectedVoiceName != null) {
            tts.voices?.firstOrNull { it.name == selectedVoiceName }?.let { tts.voice = it }
        }
        tts.setPitch(sliderPitch.value)
        tts.setSpeechRate(sliderRate.value)
        nameSpeaker?.refreshTamilVoicePrefs()
        updateNameSourceLabel()
        nameSpeaker?.speak(tts, text, currentLangCode, object : NameSpeaker.Callback {})
    }

    private fun switchLanguage(lang: String) {
        currentLangCode = lang
        updateLanguageTabsUI(lang)
        loadLanguageConfig(lang)
    }

    private fun updateLanguageTabsUI(lang: String) {
        val activeBg = R.drawable.bg_segmented_thumb
        val activeText = ContextCompat.getColor(this, R.color.primary)
        val inactiveText = ContextCompat.getColor(this, R.color.white)

        tabEnglish.background = if (lang == "en") ContextCompat.getDrawable(this, activeBg) else null
        tabEnglish.setTextColor(if (lang == "en") activeText else inactiveText)

        tabTamil.background = if (lang == "ta") ContextCompat.getDrawable(this, activeBg) else null
        tabTamil.setTextColor(if (lang == "ta") activeText else inactiveText)

        tabHindi.background = if (lang == "hi") ContextCompat.getDrawable(this, activeBg) else null
        tabHindi.setTextColor(if (lang == "hi") activeText else inactiveText)
    }

    private fun loadLanguageConfig(lang: String) {
        selectedVoiceName = VoicePrefs.getVoiceName(this, lang)
        val pitch = VoicePrefs.getPitch(this, lang)
        val rate = VoicePrefs.getRate(this, lang)

        sliderPitch.value = pitch.coerceIn(0.8f, 1.3f)
        sliderRate.value = rate.coerceIn(0.7f, 1.2f)

        pitchLabel.text = String.format(Locale.US, "Pitch: %.2fx", sliderPitch.value)
        rateLabel.text = String.format(Locale.US, "Speech Speed: %.2fx", sliderRate.value)

        inputNameRespelling.setText(VoicePrefs.getSemmozhiRespelling(this, lang))

        populateVoicesList(lang)
    }

    private fun populateVoicesList(lang: String) {
        voiceListContainer.removeAllViews()

        if (!ttsReady || textToSpeech == null) {
            helpCardContainer.visibility = View.VISIBLE
            return
        }

        val targetLocale = when (lang) {
            "ta" -> Locale("ta", "IN")
            "hi" -> Locale("hi", "IN")
            else -> Locale("en", "IN")
        }

        val allVoices = try {
            textToSpeech?.voices ?: emptySet()
        } catch (e: Exception) {
            emptySet()
        }

        val matchingVoices = allVoices.filter { v ->
            v.locale != null && v.locale.language.equals(targetLocale.language, ignoreCase = true)
        }.sortedWith(compareBy({ it.isNetworkConnectionRequired }, { it.name }))

        if (matchingVoices.isEmpty()) {
            helpCardContainer.visibility = View.VISIBLE
            return
        } else {
            helpCardContainer.visibility = View.GONE
        }

        if (selectedVoiceName == null) {
            val defaultMatch = matchingVoices.firstOrNull { !it.isNetworkConnectionRequired } ?: matchingVoices.first()
            selectedVoiceName = defaultMatch.name
        }

        matchingVoices.forEach { voice ->
            val row = LayoutInflater.from(this).inflate(R.layout.item_voice_row, voiceListContainer, false)
            val radio = row.findViewById<RadioButton>(R.id.voiceRadio)
            val title = row.findViewById<TextView>(R.id.voiceTitle)
            val meta = row.findViewById<TextView>(R.id.voiceMeta)
            val btnPlay = row.findViewById<View>(R.id.btnPlaySample)

            val isSelected = (voice.name == selectedVoiceName)
            radio.isChecked = isSelected

            val shortName = voice.name.substringAfterLast("-").uppercase(Locale.ROOT)
            title.text = "${voice.name} ($shortName)"

            val tags = mutableListOf<String>()
            if (!voice.isNetworkConnectionRequired) tags.add("Offline") else tags.add("Network Required")
            if (voice.quality >= Voice.QUALITY_HIGH) tags.add("High Quality")
            meta.text = tags.joinToString(" · ")

            row.setOnClickListener {
                selectedVoiceName = voice.name
                populateVoicesList(lang)
            }

            btnPlay.setOnClickListener {
                selectedVoiceName = voice.name
                testCurrentVoice()
            }

            voiceListContainer.addView(row)
        }
    }

    private fun testCurrentVoice() {
        val sample = when (currentLangCode) {
            "ta" -> getString(R.string.sample_ta)
            "hi" -> getString(R.string.sample_hi)
            else -> getString(R.string.sample_en)
        }
        speakSample(sample)
    }

    private fun speakSample(text: String) {
        if (!ttsReady || textToSpeech == null) return

        textToSpeech?.stop()

        val targetLocale = when (currentLangCode) {
            "ta" -> Locale("ta", "IN")
            "hi" -> Locale("hi", "IN")
            else -> Locale("en", "IN")
        }

        textToSpeech?.language = targetLocale

        if (!selectedVoiceName.isNullOrBlank()) {
            try {
                val match = textToSpeech?.voices?.firstOrNull { it.name == selectedVoiceName }
                if (match != null) {
                    textToSpeech?.voice = match
                }
            } catch (e: Exception) {
                // Ignore voice selection error
            }
        }

        textToSpeech?.setPitch(sliderPitch.value)
        textToSpeech?.setSpeechRate(sliderRate.value)

        val respelling = inputNameRespelling.text.toString().trim()
        val norm = TextNormalizer.normalize(text, currentLangCode, respelling)

        textToSpeech?.speak(norm.spokenText, TextToSpeech.QUEUE_FLUSH, null, "sample_test")
    }

    private fun openTtsSettings() {
        try {
            startActivity(Intent("com.android.settings.TTS_SETTINGS"))
        } catch (e: Exception) {
            try {
                startActivity(Intent(TextToSpeech.Engine.ACTION_INSTALL_TTS_DATA))
            } catch (e2: Exception) {
                startActivity(Intent(Settings.ACTION_SETTINGS))
            }
        }
    }

    override fun onInit(status: Int) {
        if (status == TextToSpeech.SUCCESS) {
            ttsReady = true
            runOnUiThread {
                loadLanguageConfig(currentLangCode)
                updateNameSourceLabel()
            }
        }
    }

    override fun onStop() {
        nameSpeaker?.stop()
        textToSpeech?.stop()
        super.onStop()
    }

    override fun onDestroy() {
        nameSpeaker?.shutdown()
        textToSpeech?.stop()
        textToSpeech?.shutdown()
        super.onDestroy()
    }
}
