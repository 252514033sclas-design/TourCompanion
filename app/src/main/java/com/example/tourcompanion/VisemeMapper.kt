package com.example.tourcompanion

import java.util.Locale

/**
 * Pure helper to map a spoken word in English, Tamil, or Hindi to a Semmozhi viseme mouth frame.
 */
object VisemeMapper {

    enum class Viseme { REST, A, E, O, M }

    fun map(word: String, fullText: String = "", start: Int = 0, end: Int = 0, languageCode: String = "en"): Viseme {
        val cleanWord = word.trim()
        if (cleanWord.isEmpty() || cleanWord.all { !it.isLetterOrDigit() }) {
            return Viseme.REST
        }
        val lang = languageCode.lowercase(Locale.ROOT)
        return when {
            lang.startsWith("ta") -> mapTamil(cleanWord)
            lang.startsWith("hi") -> mapHindi(cleanWord)
            else -> mapEnglish(cleanWord)
        }
    }

    fun mapWordToViseme(word: String, languageCode: String = "en"): SemmozhiAvatarView.Viseme {
        val viseme = map(word, languageCode = languageCode)
        return when (viseme) {
            Viseme.REST -> SemmozhiAvatarView.Viseme.REST
            Viseme.A -> SemmozhiAvatarView.Viseme.A
            Viseme.E -> SemmozhiAvatarView.Viseme.E
            Viseme.O -> SemmozhiAvatarView.Viseme.O
            Viseme.M -> SemmozhiAvatarView.Viseme.M
        }
    }

    private fun mapEnglish(word: String): Viseme {
        val w = word.lowercase(Locale.ROOT).filter { it.isLetter() }
        if (w.isEmpty()) return Viseme.REST

        // Bilabials: M, B, P anywhere in the word -> M
        if (w.contains('m') || w.contains('b') || w.contains('p')) {
            return Viseme.M
        }

        // Open: A, AI, AY
        if (w.contains("ai") || w.contains("ay") || w.contains('a')) {
            return Viseme.A
        }

        // Rounded: W, O, U, OO, OW
        if (w.contains('w') || w.contains("oo") || w.contains("ow") || w.contains('o') || w.contains('u')) {
            return Viseme.O
        }

        // Spread: E, I, EE, EA
        if (w.contains("ee") || w.contains("ea") || w.contains('e') || w.contains('i')) {
            return Viseme.E
        }

        return Viseme.REST
    }

    private fun mapTamil(word: String): Viseme {
        val clean = word.filter { it.isLetter() }
        if (clean.isEmpty()) return Viseme.REST

        for (ch in clean) {
            when (ch) {
                'ம', 'ப' -> return Viseme.M
                'உ', 'ஊ', 'ஒ', 'ஓ', 'ஔ' -> return Viseme.O
                'இ', 'ஈ', 'எ', 'ஏ', 'ஐ' -> return Viseme.E
                'அ', 'ஆ' -> return Viseme.A
            }
        }
        return Viseme.REST
    }

    private fun mapHindi(word: String): Viseme {
        val clean = word.filter { it.isLetter() }
        if (clean.isEmpty()) return Viseme.REST

        for (ch in clean) {
            when (ch) {
                'म', 'ब', 'प' -> return Viseme.M
                'उ', 'ऊ', 'ओ', 'औ' -> return Viseme.O
                'इ', 'ई', 'ए', 'ऐ' -> return Viseme.E
                'अ', 'आ' -> return Viseme.A
            }
        }
        return Viseme.REST
    }
}
