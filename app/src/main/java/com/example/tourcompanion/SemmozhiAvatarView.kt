package com.example.tourcompanion

import android.animation.ObjectAnimator
import android.animation.PropertyValuesHolder
import android.content.Context
import android.os.Handler
import android.os.Looper
import android.provider.Settings
import android.util.AttributeSet
import android.view.animation.LinearInterpolator
import androidx.appcompat.widget.AppCompatImageView
import kotlin.random.Random

/**
 * Animated Semmozhi using the mouth frames plus blink frames.
 * Idle: breathing + gentle sway + random blinks. Speaking: setViseme() per word.
 * Respects system "remove animations" settings.
 */
class SemmozhiAvatarView @JvmOverloads constructor(
    context: Context, attrs: AttributeSet? = null
) : AppCompatImageView(context, attrs) {

    enum class Viseme { REST, A, E, O, M }

    enum class Expression { NEUTRAL, HAPPY, CONCERNED, SORRY, NAMASTE, POINTING }

    private var currentExpression = Expression.NEUTRAL

    private val handler = Handler(Looper.getMainLooper())
    private var idleAnim: ObjectAnimator? = null
    private var currentViseme = Viseme.REST
    private var blinking = false
    private var running = false

    val isRunning: Boolean get() = running

    private val animationsOn: Boolean
        get() = try {
            Settings.Global.getFloat(
                context.contentResolver, Settings.Global.ANIMATOR_DURATION_SCALE, 1f
            ) != 0f
        } catch (e: Exception) {
            true
        }

    fun setExpression(expression: Expression) {
        currentExpression = expression
        updateFrame()
    }

    private fun frame(v: Viseme, blink: Boolean): Int = when (v) {
        Viseme.REST -> if (blink) R.drawable.semmozhi_rest_blink else R.drawable.semmozhi_rest
        Viseme.A -> if (blink) R.drawable.semmozhi_a_blink else R.drawable.semmozhi_a
        Viseme.E -> if (blink) R.drawable.semmozhi_e_blink else R.drawable.semmozhi_e
        Viseme.O -> if (blink) R.drawable.semmozhi_o_blink else R.drawable.semmozhi_o
        Viseme.M -> if (blink) R.drawable.semmozhi_m_blink else R.drawable.semmozhi_m
    }

    private fun updateFrame() {
        setImageResource(frame(currentViseme, blinking))
    }

    /** Call from lip-sync / TTS progress code. */
    fun setViseme(v: Viseme) {
        currentViseme = v
        updateFrame()
    }

    fun startIdle() {
        if (running) return
        running = true
        updateFrame()
        if (!animationsOn) return
        pivotX = width / 2f
        pivotY = height * 0.9f
        idleAnim = ObjectAnimator.ofPropertyValuesHolder(
            this,
            PropertyValuesHolder.ofFloat(SCALE_X, 1f, 1.025f, 1f),
            PropertyValuesHolder.ofFloat(SCALE_Y, 1f, 1.025f, 1f),
            PropertyValuesHolder.ofFloat(ROTATION, -1.2f, 1.2f, -1.2f)
        ).apply {
            duration = 4000
            repeatCount = ObjectAnimator.INFINITE
            interpolator = LinearInterpolator()
            start()
        }
        scheduleBlink()
    }

    fun stopIdle() {
        running = false
        idleAnim?.cancel()
        idleAnim = null
        handler.removeCallbacksAndMessages(null)
        blinking = false
        scaleX = 1f
        scaleY = 1f
        rotation = 0f
    }

    private fun scheduleBlink() {
        handler.postDelayed({
            if (!running) return@postDelayed
            blinking = true
            updateFrame()
            handler.postDelayed({
                blinking = false
                updateFrame()
                scheduleBlink()
            }, 120)
        }, Random.nextLong(2500, 5000))
    }

    override fun onDetachedFromWindow() {
        stopIdle()
        super.onDetachedFromWindow()
    }
}
