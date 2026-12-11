package com.example.tourcompanion

import android.graphics.Color
import android.os.Bundle
import android.view.ViewGroup
import android.widget.LinearLayout
import android.widget.TextView
import androidx.appcompat.app.AppCompatActivity
import androidx.lifecycle.lifecycleScope
import com.google.android.material.card.MaterialCardView
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import okhttp3.OkHttpClient
import okhttp3.Request
import org.json.JSONObject
import java.util.concurrent.TimeUnit

class DataSourcesActivity : AppCompatActivity() {

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        EdgeToEdge.apply(this)
        setContentView(R.layout.activity_data_sources)

        val container = findViewById<LinearLayout>(R.id.dataSourcesContainer)
        val prefs = getSharedPreferences("data_sources_cache", MODE_PRIVATE)
        val cached = prefs.getString("last_payload", null)

        if (!cached.isNullOrBlank()) {
            renderSources(container, cached, isOffline = true)
        } else {
            val tv = TextView(this).apply { text = "Loading verified data sources..." }
            container.addView(tv)
        }

        lifecycleScope.launch(Dispatchers.IO) {
            try {
                val client = OkHttpClient.Builder()
                    .connectTimeout(6, TimeUnit.SECONDS)
                    .readTimeout(8, TimeUnit.SECONDS)
                    .build()
                val req = Request.Builder()
                    .url("${AppConfig.BASE_URL}data-sources.php")
                    .get()
                    .build()
                val body = client.newCall(req).execute().use { resp ->
                    if (resp.isSuccessful) resp.body?.string() else null
                }
                if (!body.isNullOrBlank()) {
                    val obj = JSONObject(body)
                    if (obj.optString("status") == "success") {
                        prefs.edit().putString("last_payload", body).apply()
                        withContext(Dispatchers.Main) {
                            renderSources(container, body, isOffline = false)
                        }
                    }
                }
            } catch (_: Exception) {
                if (cached.isNullOrBlank()) {
                    withContext(Dispatchers.Main) {
                        container.removeAllViews()
                        val tv = TextView(this@DataSourcesActivity).apply {
                            text = "Unable to load data sources offline. Connect to server to refresh."
                        }
                        container.addView(tv)
                    }
                }
            }
        }
    }

    private fun renderSources(container: LinearLayout, jsonStr: String, isOffline: Boolean) {
        try {
            val root = JSONObject(jsonStr)
            val arr = root.optJSONArray("sources") ?: return
            container.removeAllViews()

            if (isOffline) {
                val note = TextView(this).apply {
                    text = "Showing cached offline data sources"
                    textSize = 12f
                    setTextColor(Color.parseColor("#64748B"))
                    setPadding(0, 0, 0, 12)
                }
                container.addView(note)
            }

            for (i in 0 until arr.length()) {
                val s = arr.optJSONObject(i) ?: continue
                val card = MaterialCardView(this).apply {
                    radius = 24f
                    cardElevation = 3f
                    setCardBackgroundColor(Color.WHITE)
                    val lp = LinearLayout.LayoutParams(
                        ViewGroup.LayoutParams.MATCH_PARENT,
                        ViewGroup.LayoutParams.WRAP_CONTENT
                    )
                    lp.bottomMargin = 24
                    layoutParams = lp
                }
                val inner = LinearLayout(this).apply {
                    orientation = LinearLayout.VERTICAL
                    setPadding(32, 28, 32, 28)
                }

                val title = TextView(this).apply {
                    text = "${s.optString("name")} (${s.optString("last_run_status").uppercase()})"
                    textSize = 15f
                    setTextColor(Color.parseColor("#0F172A"))
                    setTypeface(null, android.graphics.Typeface.BOLD)
                }
                val details = TextView(this).apply {
                    text = buildString {
                        append("Owner: ").append(s.optString("owner")).append("\n")
                        append("Licence: ").append(s.optString("licence_name"))
                            .append(" (").append(s.optString("licence_status", "verified")).append(")\n")
                        append("Terms checked: ").append(s.optString("terms_checked_on", "--")).append("\n")
                        append("Attribution: ").append(s.optString("attribution_text")).append("\n")
                        append("Rows: ").append(s.optInt("row_count", 0))
                        append(" • Updated: ").append(s.optString("updated_display"))
                    }
                    textSize = 12.5f
                    setTextColor(Color.parseColor("#334155"))
                    setPadding(0, 8, 0, 0)
                }
                inner.addView(title)
                inner.addView(details)
                card.addView(inner)
                container.addView(card)
            }
        } catch (_: Exception) {
            // Keep existing view on malformed cache
        }
    }
}
