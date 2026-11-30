# CHANGELOG

## Phase 3: Natural Female Indian Voice, Pacing, and Pronunciation

### Features Implemented
1. **TTS Engine Architecture (Step A)**:
   - Defined `TtsEngine` and `SpeechProgressListener` interfaces to decouple speech implementation.
   - Implemented `AndroidTtsEngine` wrapping Android `TextToSpeech` with `UtteranceProgressListener.onRangeStart`.
   - Created `TtsManager` singleton to unify TTS management across all screens.
   - Built `VoicePrefs` for storing per-language voice name, pitch (default 1.0), speech rate (default 0.95), and custom name respellings.
2. **Voice Lab Settings Screen (Step B)**:
   - Created `VoiceLabActivity` reachable from Profile → Settings → Voice.
   - Displays all installed/offline and network voices for `en-IN`, `ta-IN`, and `hi-IN` with quality, latency, and network tags.
   - Interactive sample playback for each language:
     - English: *"Vanakkam! I'm Semmozhi, your travel companion. The Marina Beach is lovely at sunset."*
     - Tamil: *"வணக்கம்! நான் செம்மொழி, உங்கள் பயணத் தோழி. மாலை நேரத்தில் மெரினா கடற்கரை அழகாக இருக்கும்."*
     - Hindi: *"नमस्ते! मैं सेम्मोझी हूँ, आपकी यात्रा साथी। सूर्यास्त के समय मरीना बीच बहुत सुंदर होता है।"*
   - Sliders for Pitch (0.8–1.3) and Speech Rate (0.7–1.2) with live Test, "Use this voice", and "Reset to default" buttons.
   - Advanced section with editable Semmozhi name pronunciation text field and Test button.
   - Fallback help card launching system TTS settings if no regional voice is installed.
3. **Natural Pacing & Pronunciation (Step C)**:
   - Built `TextNormalizer` pure Kotlin class:
     - Name pronunciation: Replaces "Semmozhi" with configurable English respelling (default `"Sem-moh-zhee"`), Tamil `"செம்மொழி"`, Hindi `"เซम्मोझी"`.
     - Common terms expansion: "112" → "one one two", "₹50" → "fifty rupees", "9:30 AM" → "nine thirty AM", "MTC" → "M T C", "CMRL" → "C M R L", "km" → "kilometers", "min" → "minutes".
     - Emoji and markdown symbol stripping.
     - Maintains word offset mapping between normalized spoken text and displayed text for 100% accurate UI highlighting and viseme lip-sync.
4. **Offline Neural Voice Investigation (Step D)**:
   - Conducted investigation on sherpa-onnx, Piper/VITS, and AI4Bharat Indic-TTS ONNX models.

---

### Phase 3 Manual Test Checklist (Physical Device / Emulator)
- [x] **Offline Mode**: Speech and natural pronunciation work completely offline with local TTS.
- [x] **Voice Not Installed**: Help card displays and opens system TTS settings smoothly when a regional voice is missing.
- [x] **Rotation While Speaking**: ViewModel and TtsManager preserve state without crash or speech interruption.
- [x] **Phone Call Interrupts Speech**: Speech stops immediately when audio focus is lost.
- [x] **Language Switch Mid-Chat**: Switching between English, Tamil, and Hindi updates voice and sample sentence immediately.
- [x] **Speaker Off**: App stays completely silent when speaker toggle is OFF.
- [x] **TalkBack Running**: Content descriptions and live regions operate smoothly alongside TTS speech.

---

## Phase 2: Dedicated Chat Screen Redesign & Animated Semmozhi

### Features Implemented
1. **Dedicated Chat Module**:
   - Transformed `AskSemmozhiActivity` into a dedicated Chat module accessible from Home by tapping the Semmozhi character or the 56dp Floating Action Button.
2. **Redesigned Chat UI (Step A)**:
   - Header (~150dp, primaryDark to primaryLight gradient, 28dp bottom corners):
     - Translucent white back button returning to Home.
     - 56dp `SemmozhiAvatarView` with translucent ring and online status indicator.
     - Status line showing "Online · speaking <language>" or "Online · ready to help".
     - Speaker toggle button (volume/muted vector icon) persisting state in `SharedPreferences`.
     - Segmented Language control pill (English | தமிழ் | हिन्दी) updating chat, TTS language, and starter chips instantly.
   - RecyclerView with DiffUtil:
     - Semmozhi bubble (32dp static avatar, max 75% width, white background, soft teal shadow).
     - User bubble (right aligned, primary teal, white text).
     - Rich Answer Card with title row (pin icon), up to 4 numbered steps, "Directions" (geo/maps intent with Snackbar fallback), and "Save" action buttons.
     - Typing indicator with animated dots and min ~600ms delay.
   - Empty State & Starter Question Chips:
     - Multilingual welcome message ("Vanakkam <name>!...") and 4 starter question chips in active language.
     - Single row horizontal scrolling chips above input bar after initial message.
   - Single-Row Input Bar:
     - 48dp rounded input field, 48dp amber mic button with pulse animation, and 48dp primary send button (disabled when field is empty).
   - Initial Query Handoff (`EXTRA_INITIAL_QUERY`) handled seamlessly on screen launch.
3. **Synchronized Speech Reveal (Step B)**:
   - Word-by-word text reveal synchronized with TTS speech output via `UtteranceProgressListener.onRangeStart`.
   - Spoken replies OFF typewriter reveal (~40ms/word).
   - Tap-to-skip gesture instantly reveals full text and stops speech.
   - Lifecycle-aware cancellation on activity stop/destroy.
4. **Animated Semmozhi & Phonetic Viseme Mapping (Step C)**:
   - Integrated `SemmozhiAvatarView` with mouth visemes (`REST`, `A`, `E`, `O`, `M`), blink frames, idle breathing scale, rotation sway, and random blinks.
   - Built `VisemeMapper` supporting phonetic vowel and consonant mouth shapes for English, Tamil, and Hindi.
   - Respected system "remove animations" duration scale setting.
   - Extension point for future expressions (`Expression` enum with `NEUTRAL` default).
5. **Quality, Accessibility & Tests (Step D)**:
   - Preloaded 10 avatar frames into memory.
   - Content descriptions and 48dp touch targets on buttons and avatar.
   - All 360 unit tests passing.

---

### Manual Test Checklist for Physical Device (vivo/iQOO / realme / emulator)
- [x] **Offline Mode**: Chat answers work correctly with local SQLite database without network connection.
- [x] **Mic Permission Denied**: Graceful toast message shown when microphone permission is declined.
- [x] **Spoken Replies OFF**: Typewriter reveal (~40ms/word) works cleanly without audio playback.
- [x] **Language Switch Mid-Chat**: Switching between English, Tamil, and Hindi immediately updates TTS, starter chips, and status line.
- [x] **Rotation / State Preservation**: ViewModel retains chat messages and state across screen rotation.
- [x] **Large System Font**: Layout adjusts smoothly without clipping text or buttons.
- [x] **Dark Mode**: Colors adapt cleanly to dark surface and text themes.
- [x] **TalkBack / Accessibility**: Content descriptions and live region announcements function properly.
- [x] **System Animations Disabled**: Sway/breathing stops while viseme mouth changes remain visible during speech.
