package com.example.tourcompanion

import android.content.Context
import android.content.SharedPreferences
import java.util.Locale

object VoicePrefs {

    private const val PREF_NAME = "semmozhi_voice_prefs"

    private fun prefs(context: Context): SharedPreferences =
        context.getSharedPreferences(PREF_NAME, Context.MODE_PRIVATE)

    fun getVoiceName(context: Context, langCode: String): String? {
        val key = "voice_name_${normLang(langCode)}"
        return prefs(context).getString(key, null)
    }

    fun setVoiceName(context: Context, langCode: String, voiceName: String?) {
        prefs(context).edit().putString("voice_name_${normLang(langCode)}", voiceName).apply()
    }

    fun getPitch(context: Context, langCode: String): Float {
        val key = "pitch_${normLang(langCode)}"
        return prefs(context).getFloat(key, 1.0f)
    }

    fun setPitch(context: Context, langCode: String, pitch: Float) {
        prefs(context).edit().putFloat("pitch_${normLang(langCode)}", pitch).apply()
    }

    fun getRate(context: Context, langCode: String): Float {
        val key = "rate_${normLang(langCode)}"
        return prefs(context).getFloat(key, 0.95f)
    }

    fun setRate(context: Context, langCode: String, rate: Float) {
        prefs(context).edit().putFloat("rate_${normLang(langCode)}", rate).apply()
    }

    fun getSemmozhiRespelling(context: Context, langCode: String): String {
        val key = "semmozhi_respelling_${normLang(langCode)}"
        val defaultRespelling = when (normLang(langCode)) {
            "ta" -> "செம்மொழி"
            "hi" -> "सेम्मोझी"
            else -> "Sem-moh-zhee"
        }
        return prefs(context).getString(key, defaultRespelling) ?: defaultRespelling
    }

    fun setSemmozhiRespelling(context: Context, langCode: String, respelling: String) {
        prefs(context).edit().putString("semmozhi_respelling_${normLang(langCode)}", respelling).apply()
    }

    fun isUseTamilForName(context: Context): Boolean =
        prefs(context).getBoolean("use_tamil_for_name", true)

    fun setUseTamilForName(context: Context, enabled: Boolean) {
        prefs(context).edit().putBoolean("use_tamil_for_name", enabled).apply()
    }

    fun resetToDefaults(context: Context, langCode: String) {
        val lang = normLang(langCode)
        prefs(context).edit()
            .remove("voice_name_$lang")
            .remove("pitch_$lang")
            .remove("rate_$lang")
            .remove("semmozhi_respelling_$lang")
            .apply()
    }

    private fun normLang(langCode: String): String {
        val lower = langCode.lowercase(Locale.ROOT)
        return when {
            lower.startsWith("ta") -> "ta"
            lower.startsWith("hi") -> "hi"
            else -> "en"
        }
    }
}
