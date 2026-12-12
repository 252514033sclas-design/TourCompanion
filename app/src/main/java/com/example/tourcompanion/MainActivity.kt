package com.example.tourcompanion

import android.Manifest
import android.animation.ObjectAnimator
import android.animation.ValueAnimator
import android.content.Intent
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.os.Bundle
import android.text.Editable
import android.text.InputType
import android.text.TextWatcher
import android.util.LruCache
import android.view.LayoutInflater
import android.view.View
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.TextView
import android.widget.Toast
import androidx.activity.OnBackPressedCallback
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AlertDialog
import androidx.appcompat.app.AppCompatActivity
import androidx.lifecycle.lifecycleScope
import com.google.android.material.bottomnavigation.BottomNavigationView
import com.google.android.material.floatingactionbutton.FloatingActionButton
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONObject
import java.util.concurrent.TimeUnit

class MainActivity : AppCompatActivity() {

    private lateinit var saathiView: SaathiView
    private lateinit var emergencyButton: View

    private lateinit var bottomNav: BottomNavigationView
    private lateinit var chatFab: FloatingActionButton
    private lateinit var panelHome: View
    private lateinit var panelExplore: View
    private lateinit var panelSafety: View
    private lateinit var panelProfile: View

    private var currentTabId: Int = R.id.nav_home
    private var profileNameView: TextView? = null
    private var profileEmailView: TextView? = null
    private var profileLanguageView: TextView? = null
    private var profileJoinedView: TextView? = null
    private var profileBuiltForLoggedIn: Boolean? = null

    private lateinit var locationProvider: AppLocationManager
    private var hasPromptedLocationPermission = false

    private var allDestinations: List<Destination> = emptyList()
    private var selectedExploreCategory: String = ""
    private var exploreSearchQuery: String = ""
    private var exploreDestinationsLoaded = false
    private var exploreDestinationsLoading = false

    private val destThumbCache: LruCache<Int, Bitmap> by lazy {
        val maxKb = (Runtime.getRuntime().maxMemory() / 1024L).toInt()
        val cacheKb = (maxKb / 16).coerceIn(2048, 8192)
        object : LruCache<Int, Bitmap>(cacheKb) {
            override fun sizeOf(key: Int, value: Bitmap): Int = value.byteCount / 1024
        }
    }

    private val locationPermissionLauncher =
        registerForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) { permissions ->
            val granted = permissions[Manifest.permission.ACCESS_FINE_LOCATION] == true ||
                permissions[Manifest.permission.ACCESS_COARSE_LOCATION] == true

            if (granted) {
                locationProvider.getLastKnownCoordinates()
            }
        }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        supportActionBar?.hide()
        setContentView(R.layout.activity_main)
        EdgeToEdge.apply(this)

        saathiView = findViewById(R.id.saathiView)
        emergencyButton = findViewById(R.id.emergencyButton)
        chatFab = findViewById(R.id.chatFab)

        locationProvider = AppServices.locationProvider(this)

        val openChat = {
            startActivity(Intent(this, AskSemmozhiActivity::class.java))
            overridePendingTransition(0, 0)
        }

        saathiView.setOnClickListener { openChat() }
        findViewById<View>(R.id.semmozhiHeaderFrame).setOnClickListener { openChat() }
        chatFab.setOnClickListener { openChat() }

        emergencyButton.setOnClickListener {
            startActivity(Intent(this, EmergencyActivity::class.java))
            overridePendingTransition(0, 0)
        }

        setUpTabs()
        setUpHome()
        renderRecentQueries()
        startBreathingAnimation()

        val savedTabId = savedInstanceState?.getInt("tc_current_tab_id", R.id.nav_home) ?: R.id.nav_home
        if (savedTabId != R.id.nav_home) {
            bottomNav.selectedItemId = savedTabId
        }
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        outState.putInt("tc_current_tab_id", currentTabId)
    }

    // ---------------------------------------------------------
    // Home: greeting, quick tiles
    // ---------------------------------------------------------

    private fun setUpHome() {
        updateGreeting()

        fun tile(id: Int, target: Class<*>) {
            findViewById<View>(id).setOnClickListener {
                startActivity(Intent(this, target))
                overridePendingTransition(0, 0)
            }
        }
        tile(R.id.quickTips, TipsHubActivity::class.java)
        tile(R.id.quickPacking, PackingActivity::class.java)
        tile(R.id.quickHelplines, HelplinesActivity::class.java)
    }

    private fun updateGreeting() {
        val greeting = findViewById<TextView>(R.id.greetingText)
        val first = Session.userName(this).trim().substringBefore(' ')
        greeting.text = if (Session.isLoggedIn(this) && first.isNotEmpty()) {
            getString(R.string.home_greeting_named, first)
        } else {
            getString(R.string.home_greeting_guest)
        }
    }

    private fun startBreathingAnimation() {
        try {
            val scaleX = ObjectAnimator.ofFloat(saathiView, "scaleX", 1.0f, 1.03f).apply {
                duration = 3000L
                repeatCount = ValueAnimator.INFINITE
                repeatMode = ValueAnimator.REVERSE
            }
            val scaleY = ObjectAnimator.ofFloat(saathiView, "scaleY", 1.0f, 1.03f).apply {
                duration = 3000L
                repeatCount = ValueAnimator.INFINITE
                repeatMode = ValueAnimator.REVERSE
            }
            scaleX.start()
            scaleY.start()
        } catch (e: Exception) {
            // Ignore animation errors on reduced motion or unsupported devices
        }
    }

    // ---------------------------------------------------------
    // Tabs: Home / Explore / Safety / Profile
    // ---------------------------------------------------------

    private fun setUpTabs() {
        bottomNav = findViewById(R.id.bottomNav)
        panelHome = findViewById(R.id.panelHome)
        panelExplore = findViewById(R.id.panelExplore)
        panelSafety = findViewById(R.id.panelSafety)
        panelProfile = findViewById(R.id.panelProfile)

        val explore = findViewById<LinearLayout>(R.id.exploreContainer)
        row(explore, "🧭", R.string.menu_tips, R.string.menu_tips_sub, TipsHubActivity::class.java)
        row(explore, "🎒", R.string.menu_packing, R.string.menu_packing_sub, PackingActivity::class.java)

        val safety = findViewById<LinearLayout>(R.id.safetyContainer)
        row(safety, "SOS", R.string.menu_emergency, R.string.menu_emergency_sub, EmergencyActivity::class.java, "#E52525")
        row(safety, "☎️", R.string.menu_helplines, R.string.menu_helplines_sub, HelplinesActivity::class.java)

        updateProfileData(fetchRemote = true)

        bottomNav.setOnItemSelectedListener { item ->
            if (item.itemId != currentTabId) {
                showPanel(item.itemId)
            }
            true
        }

        // Back from another tab returns to Home first; back on Home leaves the app.
        onBackPressedDispatcher.addCallback(this, object : OnBackPressedCallback(true) {
            override fun handleOnBackPressed() {
                if (currentTabId != R.id.nav_home) {
                    bottomNav.selectedItemId = R.id.nav_home
                } else {
                    isEnabled = false
                    onBackPressedDispatcher.onBackPressed()
                }
            }
        })

        lifecycleScope.launch(Dispatchers.IO) {
            AppServices.travelTipsRepository(applicationContext).syncTips()
        }

        loadImdWeatherStatus()
        setupExploreDestinations()
    }

    private fun loadImdWeatherStatus() {
        val tvHomeTemp = findViewById<TextView>(R.id.tvHomeWeatherTemp) ?: return
        val tvHomeBody = findViewById<TextView>(R.id.tvHomeWeatherBody) ?: return
        val tvHomePacking = findViewById<TextView>(R.id.tvHomeWeatherPacking) ?: return
        val tvHomeFooter = findViewById<TextView>(R.id.tvHomeWeatherFooter) ?: return
        val tvSafetyBody = findViewById<TextView>(R.id.tvSafetyWarningsBody) ?: return
        val tvSafetyFooter = findViewById<TextView>(R.id.tvSafetyWarningsFooter) ?: return

        val prefs = getSharedPreferences("imd_weather_cache", MODE_PRIVATE)
        val cachedJson = prefs.getString("last_payload", null)
        if (!cachedJson.isNullOrBlank()) {
            renderImdWeatherJson(cachedJson, isOfflineFallback = true, tvHomeTemp, tvHomeBody, tvHomePacking, tvHomeFooter, tvSafetyBody, tvSafetyFooter)
        }

        lifecycleScope.launch(Dispatchers.IO) {
            try {
                val client = OkHttpClient.Builder()
                    .connectTimeout(6, TimeUnit.SECONDS)
                    .readTimeout(8, TimeUnit.SECONDS)
                    .build()
                val req = Request.Builder()
                    .url("${AppConfig.BASE_URL}weather-status.php")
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
                            renderImdWeatherJson(body, isOfflineFallback = false, tvHomeTemp, tvHomeBody, tvHomePacking, tvHomeFooter, tvSafetyBody, tvSafetyFooter)
                        }
                    }
                }
            } catch (_: Exception) {
                // Keep cached offline fallback if already rendered; otherwise show empty/offline state
                if (cachedJson.isNullOrBlank()) {
                    withContext(Dispatchers.Main) {
                        tvHomeBody.text = "Weather unavailable offline. Connect to server to load IMD Chennai weather."
                        tvHomeFooter.text = "Updated -- - Source: IMD Chennai"
                        tvSafetyBody.text = "District warnings unavailable offline."
                        tvSafetyFooter.text = "Updated -- - Source: IMD Chennai"
                    }
                }
            }
        }
    }

    private fun renderImdWeatherJson(
        jsonStr: String,
        isOfflineFallback: Boolean,
        tvHomeTemp: TextView,
        tvHomeBody: TextView,
        tvHomePacking: TextView,
        tvHomeFooter: TextView,
        tvSafetyBody: TextView,
        tvSafetyFooter: TextView
    ) {
        try {
            val root = JSONObject(jsonStr)
            val primary = root.optJSONObject("primary")
            val updatedDisplay = root.optString("updated_display").ifBlank { root.optString("updated_at", "--") }
            val sourceName = root.optString("source_name", "IMD Chennai").ifBlank { "IMD Chennai" }
            val offlineSuffix = if (isOfflineFallback) " (Cached offline)" else ""
            val footerText = "Updated $updatedDisplay - Source: $sourceName$offlineSuffix"

            if (primary != null) {
                val tMax = primary.optString("temp_max_c", "--")
                val tMin = primary.optString("temp_min_c", "--")
                tvHomeTemp.text = "${tMax}°C"
                tvHomeBody.text = "${primary.optString("station_name")}: ${primary.optString("forecast_text")} (Min ${tMin}°C)"
                val pack = root.optString("packing_suggestion")
                if (pack.isNotBlank()) {
                    tvHomePacking.visibility = View.VISIBLE
                    tvHomePacking.text = "Packing tip: $pack"
                } else {
                    tvHomePacking.visibility = View.GONE
                }
            } else {
                tvHomeTemp.text = "--°C"
                tvHomeBody.text = "No IMD Chennai weather observations stored yet."
                tvHomePacking.visibility = View.GONE
            }
            tvHomeFooter.text = footerText

            val warnings = root.optJSONArray("warnings")
            if (warnings != null && warnings.length() > 0) {
                val sb = StringBuilder()
                for (i in 0 until warnings.length()) {
                    val w = warnings.optJSONObject(i) ?: continue
                    if (sb.isNotEmpty()) sb.append("\n")
                    sb.append("• ").append(w.optString("district")).append(": ")
                        .append(w.optString("warning_type")).append(" — ")
                        .append(w.optString("warning_text"))
                }
                tvSafetyBody.text = sb.toString()
            } else {
                tvSafetyBody.text = "No district weather warnings stored yet."
            }
            tvSafetyFooter.text = footerText
        } catch (_: Exception) {
            // Ignore malformed cache
        }
    }

    private fun row(
        container: LinearLayout,
        icon: String,
        title: Int,
        subtitle: Int,
        target: Class<*>,
        accent: String? = null
    ) {
        UiKit.addMenuRow(container, icon, getString(title), getString(subtitle), accent) {
            startActivity(Intent(this, target))
            overridePendingTransition(0, 0)
        }
    }

    private fun showPanel(itemId: Int) {
        if (itemId == currentTabId) return
        currentTabId = itemId

        panelHome.visibility = if (itemId == R.id.nav_home) View.VISIBLE else View.GONE
        panelExplore.visibility = if (itemId == R.id.nav_explore) View.VISIBLE else View.GONE
        panelSafety.visibility = if (itemId == R.id.nav_safety) View.VISIBLE else View.GONE
        panelProfile.visibility = if (itemId == R.id.nav_profile) View.VISIBLE else View.GONE

        chatFab.visibility = if (itemId == R.id.nav_home) View.VISIBLE else View.GONE

        if (itemId == R.id.nav_profile) {
            updateProfileData(fetchRemote = false)
        } else if (itemId == R.id.nav_explore && !exploreDestinationsLoaded && !exploreDestinationsLoading) {
            loadExploreDestinations()
        }
    }

    // ---------------------------------------------------------
    // Profile tab: who you are, tools, log out, delete account
    // ---------------------------------------------------------

    private fun ensureProfileBuilt(loggedIn: Boolean) {
        if (profileBuiltForLoggedIn == loggedIn) {
            return
        }

        val container = findViewById<LinearLayout>(R.id.profileContainer)
        container.removeAllViews()

        val header = LayoutInflater.from(this).inflate(R.layout.item_profile_header, container, false)
        profileNameView = header.findViewById(R.id.profileName)
        profileEmailView = header.findViewById(R.id.profileEmail)
        profileLanguageView = header.findViewById(R.id.profileLanguage)
        profileJoinedView = header.findViewById(R.id.profileJoined)

        container.addView(header)

        row(container, "⚙️", R.string.menu_settings, R.string.menu_settings_sub, SettingsActivity::class.java)
        UiKit.addMenuRow(container, "📊", "Data Sources", "Licences, attribution & sync status") {
            startActivity(Intent(this, DataSourcesActivity::class.java))
            overridePendingTransition(0, 0)
        }
        row(container, "ℹ️", R.string.menu_about, R.string.menu_about_sub, AboutActivity::class.java)

        if (loggedIn) {
            UiKit.addMenuRow(container, "↩", getString(R.string.menu_logout), getString(R.string.menu_logout_sub)) {
                confirmLogout()
            }
            UiKit.addMenuRow(
                container, "🗑️", getString(R.string.menu_delete), getString(R.string.menu_delete_sub), "#E52525"
            ) {
                confirmDelete()
            }
        } else {
            UiKit.addMenuRow(container, "🔐", getString(R.string.menu_login), getString(R.string.menu_login_sub)) {
                startActivity(Intent(this, AuthActivity::class.java))
                overridePendingTransition(0, 0)
            }
        }

        profileBuiltForLoggedIn = loggedIn
    }

    private fun updateProfileData(fetchRemote: Boolean = false) {
        val loggedIn = Session.isLoggedIn(this)
        ensureProfileBuilt(loggedIn)

        val nameView = profileNameView ?: return
        val emailView = profileEmailView ?: return
        val languageView = profileLanguageView ?: return
        val joinedView = profileJoinedView ?: return

        nameView.text = if (loggedIn) Session.userName(this) else getString(R.string.profile_guest)
        emailView.text = if (loggedIn) Session.userEmail(this) else getString(R.string.profile_guest_sub)

        if (loggedIn) {
            val cachedLang = Session.userLanguage(this)
            if (cachedLang.isNotBlank()) {
                languageView.visibility = View.VISIBLE
                languageView.text = "Language: $cachedLang"
            } else {
                languageView.visibility = View.GONE
            }

            val cachedJoined = Session.userCreatedAt(this)
            if (cachedJoined.isNotBlank()) {
                joinedView.visibility = View.VISIBLE
                joinedView.text = "Joined: $cachedJoined"
            } else {
                joinedView.visibility = View.GONE
            }

            if (fetchRemote) {
                val userId = Session.userId(this)
                lifecycleScope.launch {
                    val profile = AppServices.userRepository(applicationContext).getProfile(userId)
                    if (profile != null) {
                        Session.updateProfile(this@MainActivity, profile)
                        nameView.text = profile.name
                        emailView.text = profile.email
                        if (profile.language.isNotBlank()) {
                            languageView.visibility = View.VISIBLE
                            languageView.text = "Language: ${profile.language}"
                        }
                        if (profile.createdAt.isNotBlank()) {
                            joinedView.visibility = View.VISIBLE
                            joinedView.text = "Joined: ${profile.createdAt}"
                        }
                    }
                }
            }
        } else {
            languageView.visibility = View.GONE
            joinedView.visibility = View.GONE
        }
    }

    private fun confirmLogout() {
        AlertDialog.Builder(this)
            .setTitle(R.string.logout_title)
            .setMessage(R.string.logout_message)
            .setPositiveButton(R.string.logout_confirm) { _, _ ->
                Session.logOut(this)
                openWelcomeScreen()
            }
            .setNegativeButton(android.R.string.cancel, null)
            .show()
    }

    private fun confirmDelete() {
        val density = resources.displayMetrics.density
        val padding = (20 * density).toInt()

        val password = EditText(this).apply {
            hint = getString(R.string.delete_password_hint)
            inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_PASSWORD
        }
        val frame = FrameLayout(this).apply {
            setPadding(padding, padding / 2, padding, 0)
            addView(password)
        }

        AlertDialog.Builder(this)
            .setTitle(R.string.delete_title)
            .setMessage(R.string.delete_message)
            .setView(frame)
            .setPositiveButton(R.string.delete_confirm) { _, _ -> deleteAccount(password.text.toString()) }
            .setNegativeButton(android.R.string.cancel, null)
            .show()
    }

    private fun deleteAccount(password: String) {
        val userId = Session.userId(this)

        lifecycleScope.launch {
            val deleted = AppServices.userRepository(applicationContext).deleteAccount(userId, password)

            if (deleted) {
                Prefs.deleteUserData(this@MainActivity, userId)
                Session.logOut(this@MainActivity)
                Toast.makeText(this@MainActivity, R.string.delete_done, Toast.LENGTH_LONG).show()
                openWelcomeScreen()
            } else {
                Toast.makeText(this@MainActivity, R.string.delete_wrong_password, Toast.LENGTH_LONG).show()
            }
        }
    }

    /** Starts the login screen as the only screen, so Back cannot return to a logged-out Home. */
    private fun openWelcomeScreen() {
        startActivity(
            Intent(this, AuthActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TASK)
        )
        overridePendingTransition(0, 0)
        finish()
    }

    override fun onResume() {
        super.onResume()
        // The user may have just logged in from the Profile tab.
        if (::panelProfile.isInitialized) {
            updateProfileData(fetchRemote = false)
            updateGreeting()
        }
        renderRecentQueries()
    }

    private fun initForegroundLocation() {
        if (locationProvider.hasLocationPermission()) {
            locationProvider.getLastKnownCoordinates()
        } else if (!hasPromptedLocationPermission) {
            hasPromptedLocationPermission = true
            locationPermissionLauncher.launch(
                arrayOf(
                    Manifest.permission.ACCESS_FINE_LOCATION,
                    Manifest.permission.ACCESS_COARSE_LOCATION
                )
            )
        }
    }

    // ---------------------------------------------------------
    // Explore tab: dynamic verified + approved collected Chennai destinations
    // ---------------------------------------------------------

    private fun setupExploreDestinations() {
        val searchInput = findViewById<EditText>(R.id.exploreSearchInput)
        val retryButton = findViewById<View>(R.id.exploreRetryButton)

        searchInput.addTextChangedListener(object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) = Unit
            override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) = Unit
            override fun afterTextChanged(s: Editable?) {
                exploreSearchQuery = s?.toString()?.trim().orEmpty()
                renderExploreDestinations()
            }
        })

        retryButton.setOnClickListener {
            loadExploreDestinations()
        }

        loadExploreDestinations()
    }

    private val approvedSourceNames = mutableMapOf<Int, Pair<String, String>>()

    private fun loadExploreDestinations() {
        if (exploreDestinationsLoading) return
        exploreDestinationsLoading = true

        val subtitleView = findViewById<TextView>(R.id.exploreDestinationsSubtitle)
        val errorBox = findViewById<View>(R.id.exploreErrorBox)
        subtitleView.text = "Loading verified destinations..."
        errorBox.visibility = View.GONE

        lifecycleScope.launch {
            // Fetch approved-only Tamil/Hindi names from destination-sources.php
            withContext(Dispatchers.IO) {
                try {
                    val client = OkHttpClient.Builder()
                        .connectTimeout(5, TimeUnit.SECONDS)
                        .readTimeout(6, TimeUnit.SECONDS)
                        .build()
                    val req = Request.Builder().url("${AppConfig.BASE_URL}destination-sources.php").get().build()
                    val body = client.newCall(req).execute().use { resp -> if (resp.isSuccessful) resp.body?.string() else null }
                    if (!body.isNullOrBlank()) {
                        val root = JSONObject(body)
                        val arr = root.optJSONArray("destination_checks")
                        if (arr != null) {
                            approvedSourceNames.clear()
                            for (i in 0 until arr.length()) {
                                val item = arr.optJSONObject(i) ?: continue
                                if (item.optString("approval_status") != "approved") continue
                                val did = item.optInt("destination_id", 0)
                                val ta = item.optString("tamil_name").takeIf { it.isNotBlank() && it != "null" } ?: ""
                                val hi = item.optString("hindi_name").takeIf { it.isNotBlank() && it != "null" } ?: ""
                                val attr = item.optString("attribution", "Wikidata (CC0)")
                                val combined = listOfNotNull(
                                    if (ta.isNotBlank()) "TA: $ta" else null,
                                    if (hi.isNotBlank()) "HI: $hi" else null
                                ).joinToString(" • ")
                                if (did > 0 && combined.isNotBlank()) {
                                    approvedSourceNames[did] = Pair(combined, attr)
                                }
                            }
                        }
                    }
                } catch (_: Exception) {
                    // Approved source enrichment is optional
                }
            }
            val result = DestinationApiClient().getDestinations(city = "Chennai")
            exploreDestinationsLoading = false

            when (result) {
                is DestinationApiClient.Response.Success -> {
                    allDestinations = result.data
                    exploreDestinationsLoaded = true
                    val count = allDestinations.size
                    val verifiedCount = allDestinations.count { it.verificationLevel != "collected" }
                    findViewById<TextView>(R.id.exploreDestinationsTitle).text =
                        "Explore Chennai ($count destinations)"
                    subtitleView.text = "$count destinations ($verifiedCount verified)"
                    renderExploreCategoryChips()
                    renderExploreDestinations()
                }
                is DestinationApiClient.Response.Error -> {
                    showExploreError("Could not load destinations (HTTP ${result.code}).")
                }
                is DestinationApiClient.Response.Failure -> {
                    showExploreError("Unable to reach server. Check Wi-Fi / XAMPP and tap Retry.")
                }
            }
        }
    }

    private fun showExploreError(message: String) {
        findViewById<TextView>(R.id.exploreDestinationsSubtitle).text = "Offline or server unavailable"
        findViewById<TextView>(R.id.exploreErrorText).text = message
        findViewById<View>(R.id.exploreErrorBox).visibility = View.VISIBLE
    }

    private fun renderExploreCategoryChips() {
        val chipRow = findViewById<LinearLayout>(R.id.exploreCategoryChips)
        chipRow.removeAllViews()

        val categories = listOf("") + allDestinations
            .map { it.category.trim() }
            .filter { it.isNotEmpty() }
            .distinct()
            .sorted()

        val density = resources.displayMetrics.density
        val padH = (14 * density).toInt()
        val padV = (7 * density).toInt()
        val marginEnd = (8 * density).toInt()

        for (cat in categories) {
            val isSelected = selectedExploreCategory == cat
            val label = if (cat.isEmpty()) "All (${allDestinations.size})" else cat
            val chip = TextView(this).apply {
                text = label
                textSize = 12.5f
                setSingleLine(true)
                ellipsize = null
                setTypeface(null, if (isSelected) Typeface.BOLD else Typeface.NORMAL)
                setTextColor(Color.parseColor(if (isSelected) "#FFFFFF" else "#334155"))
                setPadding(padH, padV, padH, padV)
                background = GradientDrawable().apply {
                    shape = GradientDrawable.RECTANGLE
                    cornerRadius = 999f * density
                    setColor(Color.parseColor(if (isSelected) "#0F766E" else "#F1F5F9"))
                    if (!isSelected) {
                        setStroke((1 * density).toInt(), Color.parseColor("#CBD5E1"))
                    }
                }
                layoutParams = LinearLayout.LayoutParams(
                    LinearLayout.LayoutParams.WRAP_CONTENT,
                    LinearLayout.LayoutParams.WRAP_CONTENT
                ).apply { setMargins(0, 0, marginEnd, 0) }
                setOnClickListener {
                    selectedExploreCategory = cat
                    renderExploreCategoryChips()
                    renderExploreDestinations()
                }
            }
            chipRow.addView(chip)
        }
    }

    private fun renderExploreDestinations() {
        val container = findViewById<LinearLayout>(R.id.exploreDestinationsContainer)
        container.removeAllViews()

        val query = exploreSearchQuery.lowercase()
        val filtered = allDestinations.filter { dest ->
            val catOk = selectedExploreCategory.isEmpty() || dest.category.equals(selectedExploreCategory, ignoreCase = true)
            val queryOk = query.isEmpty() ||
                dest.name.lowercase().contains(query) ||
                dest.nameTa.lowercase().contains(query) ||
                dest.nameHi.lowercase().contains(query) ||
                dest.area.lowercase().contains(query) ||
                dest.category.lowercase().contains(query) ||
                dest.searchTags.lowercase().contains(query) ||
                dest.overview.lowercase().contains(query)
            catOk && queryOk
        }

        if (filtered.isEmpty() && exploreDestinationsLoaded) {
            val emptyView = TextView(this).apply {
                text = "No matching destinations found."
                textSize = 14f
                setTextColor(Color.parseColor("#64748B"))
                setPadding(0, (16 * resources.displayMetrics.density).toInt(), 0, (8 * resources.displayMetrics.density).toInt())
            }
            container.addView(emptyView)
            return
        }

        val inflater = LayoutInflater.from(this)
        val thumbTargetPx = resources.getDimensionPixelSize(R.dimen.dest_thumb_size)
        for (dest in filtered) {
            val card = inflater.inflate(R.layout.item_destination_card, container, false)
            val imgView = card.findViewById<ImageView>(R.id.destImage)
            val iconView = card.findViewById<TextView>(R.id.destCategoryIcon)
            val imgResId = destinationImageFor(dest)
            if (imgResId != 0) {
                imgView.visibility = View.VISIBLE
                iconView.visibility = View.GONE
                loadDestinationThumbnail(imgResId, imgView, thumbTargetPx)
            } else {
                imgView.visibility = View.GONE
                iconView.text = categoryIconFor(dest.category)
                iconView.visibility = View.VISIBLE
            }
            val tierTag = if (dest.verificationLevel == "collected") " • Collected data" else " • Verified"
            card.findViewById<TextView>(R.id.destCategoryBadge).text =
                dest.category.ifBlank { "Destination" } + tierTag
            card.findViewById<TextView>(R.id.destName).text = NameFormatter.clean(dest.name)
            val approvedNames = approvedSourceNames[dest.id]
            val overviewText = dest.overview.ifBlank { "Tap to view details, timings, and travel routes." }
            card.findViewById<TextView>(R.id.destOverview).text = if (approvedNames != null) {
                "${approvedNames.first}\nSource: ${approvedNames.second}\n$overviewText"
            } else {
                overviewText
            }
            card.setOnClickListener { showDestinationDialog(dest) }
            container.addView(card)
        }
    }

    private fun loadDestinationThumbnail(resId: Int, target: ImageView, targetPx: Int) {
        target.tag = resId
        val cached = destThumbCache.get(resId)
        if (cached != null && !cached.isRecycled) {
            target.setImageBitmap(cached)
            return
        }
        target.setImageDrawable(null)
        lifecycleScope.launch(Dispatchers.IO) {
            val bmp = decodeSampledBitmap(resId, targetPx, targetPx)
            if (bmp != null) {
                destThumbCache.put(resId, bmp)
                withContext(Dispatchers.Main) {
                    if (target.tag == resId) {
                        target.setImageBitmap(bmp)
                    }
                }
            }
        }
    }

    private fun decodeSampledBitmap(resId: Int, reqWidth: Int, reqHeight: Int): Bitmap? {
        return try {
            val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
            BitmapFactory.decodeResource(resources, resId, bounds)
            var inSampleSize = 1
            if (bounds.outHeight > reqHeight || bounds.outWidth > reqWidth) {
                val halfH = bounds.outHeight / 2
                val halfW = bounds.outWidth / 2
                while ((halfH / inSampleSize) >= reqHeight && (halfW / inSampleSize) >= reqWidth) {
                    inSampleSize *= 2
                }
            }
            val opts = BitmapFactory.Options().apply {
                this.inSampleSize = inSampleSize
                this.inPreferredConfig = Bitmap.Config.RGB_565
            }
            BitmapFactory.decodeResource(resources, resId, opts)
        } catch (_: OutOfMemoryError) {
            null
        }
    }

    private fun destinationImageFor(dest: Destination): Int {
        if (dest.id <= 0) return 0
        return resources.getIdentifier("dest_${dest.id}", "drawable", packageName)
    }

    private fun categoryIconFor(category: String): String {
        val c = category.lowercase()
        return when {
            c.contains("beach") -> "🏖️"
            c.contains("temple") || c.contains("religious") -> "🛕"
            c.contains("mall") || c.contains("shop") -> "🛍️"
            c.contains("park") || c.contains("eco") -> "🌳"
            c.contains("museum") || c.contains("library") || c.contains("heritage") -> "🏛️"
            c.contains("theme") || c.contains("zoo") -> "🎡"
            else -> "📍"
        }
    }

    private fun renderRecentQueries() {
        val section = findViewById<View>(R.id.recentQueriesSection) ?: return
        val container = findViewById<LinearLayout>(R.id.recentQueriesContainer) ?: return
        val prefs = getSharedPreferences("tour_prefs", MODE_PRIVATE)
        val answersMap = runCatching {
            JSONObject(prefs.getString("tc_recent_answers", "{}") ?: "{}")
        }.getOrDefault(JSONObject())
        val localItems = (prefs.getString("tc_recent_queries", "")
            ?.split("\n")
            ?.filter { it.isNotBlank() }
            ?.take(3)
            ?: emptyList())
            .map { q -> q to answersMap.optString(q, "") }

        bindRecentQueryRows(section, container, localItems)

        val userId = Session.userId(this)
        if (Session.isLoggedIn(this) && userId > 0L) {
            lifecycleScope.launch(Dispatchers.IO) {
                val remote = fetchRemoteRecentQueries(userId)
                if (remote.isNotEmpty()) {
                    val updatedAnswers = JSONObject(answersMap.toString())
                    remote.forEach { (q, a) ->
                        if (a.isNotBlank()) updatedAnswers.put(q, a)
                    }
                    prefs.edit()
                        .putString("tc_recent_queries", remote.joinToString("\n") { it.first })
                        .putString("tc_recent_answers", updatedAnswers.toString())
                        .apply()
                    val merged = remote.map { (q, a) -> q to (a.ifBlank { updatedAnswers.optString(q, "") }) }
                    withContext(Dispatchers.Main) {
                        bindRecentQueryRows(section, container, merged)
                    }
                }
            }
        }
    }

    private fun bindRecentQueryRows(
        section: View,
        container: LinearLayout,
        items: List<Pair<String, String>>
    ) {
        container.removeAllViews()
        if (items.isEmpty()) {
            section.visibility = View.GONE
            return
        }
        section.visibility = View.VISIBLE
        items.forEach { (q, savedAnswer) ->
            val sub = if (savedAnswer.isNotBlank()) "Tap to view saved answer" else "Tap to ask again"
            UiKit.addMenuRow(container, "🕘", q, sub) {
                val intent = Intent(this, AskSemmozhiActivity::class.java)
                if (savedAnswer.isNotBlank()) {
                    intent.putExtra("EXTRA_SAVED_QUERY", q)
                    intent.putExtra("EXTRA_SAVED_ANSWER", savedAnswer)
                } else {
                    intent.putExtra("EXTRA_INITIAL_QUERY", q)
                }
                startActivity(intent)
                overridePendingTransition(0, 0)
            }
        }
    }

    private fun fetchRemoteRecentQueries(userId: Long): List<Pair<String, String>> {
        val authToken = Session.authToken(this)
        if (authToken.isBlank()) return emptyList()
        return runCatching {
            val client = OkHttpClient.Builder()
                .connectTimeout(5, TimeUnit.SECONDS)
                .readTimeout(5, TimeUnit.SECONDS)
                .build()
            val body = JSONObject()
                .put("user_id", userId)
                .put("limit", 3)
                .toString()
                .toRequestBody("application/json; charset=utf-8".toMediaType())
            val req = Request.Builder()
                .url(AppConfig.RECENT_QUERIES_URL)
                .header("Authorization", "Bearer $authToken")
                .post(body)
                .build()
            client.newCall(req).execute().use { resp ->
                if (!resp.isSuccessful) return emptyList()
                val raw = resp.body?.string() ?: return emptyList()
                val json = JSONObject(raw)
                val itemsArr = json.optJSONArray("items")
                if (itemsArr != null) {
                    val out = ArrayList<Pair<String, String>>(itemsArr.length())
                    for (i in 0 until itemsArr.length()) {
                        val obj = itemsArr.optJSONObject(i) ?: continue
                        val q = obj.optString("question", "").trim()
                        val a = obj.optString("answer", "").trim()
                        if (q.isNotEmpty()) out.add(q to a)
                    }
                    return out.take(3)
                }
                val arr = json.optJSONArray("queries") ?: return emptyList()
                val out = ArrayList<Pair<String, String>>(arr.length())
                for (i in 0 until arr.length()) {
                    val q = arr.optString(i, "").trim()
                    if (q.isNotEmpty()) out.add(q to "")
                }
                out.take(3)
            }
        }.getOrDefault(emptyList())
    }

    private fun showDestinationDialog(dest: Destination) {
        val cleanName = NameFormatter.clean(dest.name)
        val approvedNames = approvedSourceNames[dest.id]
        val details = buildString {
            if (approvedNames != null) {
                append("${approvedNames.first}\n(Source: ${approvedNames.second})\n\n")
            }
            if (dest.category.isNotBlank()) append("Category: ${dest.category}\n\n")
            if (dest.overview.isNotBlank()) append("${dest.overview}\n\n")
            if (dest.timings.isNotBlank()) append("Timings: ${dest.timings}\n")
            if (dest.entryFee.isNotBlank()) append("Entry Fee: ${dest.entryFee}\n")
            if (dest.bestTimeToVisit.isNotBlank()) append("Best Time: ${dest.bestTimeToVisit}\n")
            if (dest.howToReach.isNotBlank()) append("\nHow to Reach:\n${dest.howToReach}\n")
            if (dest.thingsToDo.isNotBlank()) append("\nThings to Do:\n${dest.thingsToDo}\n")
            if (dest.safetyTips.isNotBlank()) append("\nSafety Tips:\n${dest.safetyTips}\n")
            if (dest.nearbyAttractions.isNotBlank()) append("\nNearby:\n${dest.nearbyAttractions}")
        }.trim()

        AlertDialog.Builder(this)
            .setTitle(cleanName)
            .setMessage(details.ifBlank { "Verified Chennai destination." })
            .setPositiveButton("Ask Semmozhi") { _, _ ->
                startActivity(
                    Intent(this, AskSemmozhiActivity::class.java)
                        .putExtra("EXTRA_INITIAL_QUERY", "Tell me about $cleanName")
                )
            }
            .setNeutralButton("Get directions") { _, _ ->
                startActivity(
                    Intent(this, AskSemmozhiActivity::class.java)
                        .putExtra("EXTRA_INITIAL_QUERY", "How do I go to $cleanName?")
                )
            }
            .setNegativeButton("Close", null)
            .show()
    }
}
