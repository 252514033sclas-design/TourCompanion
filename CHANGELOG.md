# Changelog

## Unreleased — NameSpeaker (Native "Semmozhi" Pronunciation)

### Added
- `NameSegmenter` (`app/src/main/java/com/example/tourcompanion/NameSegmenter.kt`): Splits non-Tamil speech text into `TEXT` and `NAME` segments at occurrences of `"Semmozhi"`, `"செம்மொழி"`, and `"सेम्मोझी"` (case-insensitive) while preserving exact display character offsets for word highlighting. Skips splitting when app language is Tamil (`ta`).
- `NameSpeaker` (`app/src/main/java/com/example/tourcompanion/NameSpeaker.kt`): Plays `TEXT` segments with the user's selected main TTS voice and `NAME` segments in priority order:
  1. Bundled `res/raw/semmozhi_name` recording via preloaded `MediaPlayer` (if present),
  2. Secondary offline `ta-IN` `TextToSpeech` instance speaking `"செம்மொழி"` with Tamil `VoicePrefs`,
  3. Fallback respelling in the main `TextToSpeech` voice.
- `NameSourceResolver` & `NamePlaybackController`: Pure-Kotlin source resolution, `E -> M -> O -> E -> REST` viseme timeline builder, and interruption-safe sequential playback state machine.
- `VoicePrefs.isUseTamilForName` / `VoicePrefs.setUseTamilForName` (default `true`).
- Voice Lab `"Advanced: Name Pronunciation"` card updates (`activity_voice_lab.xml`, `VoiceLabActivity.kt`): active source indicator (`Bundled recording` / `Tamil voice (ta-IN)` / `Fallback respelling`), `"Use Tamil voice for the name"` switch, and Test button speaking `"Vanakkam! I'm Semmozhi, your travel companion."` via `NameSpeaker`.
- `AskSemmozhiActivity` integration: Routes spoken replies through `NameSpeaker` with lip-sync visemes, word-range highlight, and full stop/shutdown on new question, speaker off, chat tap, `onStop`, and `onDestroy`.
- Unit tests in `app/src/test/java/com/example/tourcompanion/NameSpeakerTest.kt`.

### Manual Phone Verification Checklist
- [ ] **Tamil voice installed (default ON):** Open Voice Lab -> verify source shows `Tamil voice (ta-IN)` -> tap Test -> `"Vanakkam! I'm"` and `", your travel companion."` speak in English voice, `"Semmozhi"` speaks in Tamil voice with `< ~80ms` gap.
- [ ] **Tamil voice missing / toggle OFF:** Turn `"Use Tamil voice for the name"` OFF (or test on a device without `ta-IN` TTS data) -> verify source shows `Fallback respelling` -> tap Test -> speaks the whole sentence smoothly using the configured respelling in the main voice.
- [ ] **Speaker off:** In Ask Semmozhi, start a reply containing `"Semmozhi"` and tap the speaker mute icon mid-sentence -> speech, Tamil name clip, word highlight, and avatar mouth movement stop immediately (`REST` pose).
- [ ] **Interrupt mid-name:** Ask a new question or press Back / Home while `"Semmozhi"` is being spoken -> `NAME` playback stops immediately and does not continue into the next segment.
