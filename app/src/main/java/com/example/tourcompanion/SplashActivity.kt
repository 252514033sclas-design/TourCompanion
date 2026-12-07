package com.example.tourcompanion

import android.app.Activity
import android.content.Intent
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import androidx.appcompat.app.AppCompatActivity

class SplashActivity : AppCompatActivity() {

    private val handler = Handler(Looper.getMainLooper())

    private val goNext = Runnable {
        // First time (or after logging out): welcome / login screen. Otherwise straight to Home.
        val next = if (Session.hasChosen(this)) MainActivity::class.java else AuthActivity::class.java
        startActivity(Intent(this, next))
        finish()
        if (Build.VERSION.SDK_INT >= 34) {
            overrideActivityTransition(Activity.OVERRIDE_TRANSITION_OPEN, 0, 0)
            overrideActivityTransition(Activity.OVERRIDE_TRANSITION_CLOSE, 0, 0)
        } else {
            @Suppress("DEPRECATION")
            overridePendingTransition(0, 0)
        }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setContentView(R.layout.activity_splash)
        EdgeToEdge.apply(this, lightNavigationBar = false)

        // Preload offline travel tips and GTFS transit index in background while splash is showing.
        val appContext = applicationContext
        Thread {
            runCatching { AppServices.queryProcessor(appContext).warmUp() }
            runCatching { OfflineTransitGraph.warmUp() }
        }.start()

        handler.postDelayed(goNext, 1200)
    }

    override fun onDestroy() {
        handler.removeCallbacks(goNext)
        super.onDestroy()
    }
}
