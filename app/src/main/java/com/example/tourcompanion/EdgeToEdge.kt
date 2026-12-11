package com.example.tourcompanion

import android.app.Activity
import android.graphics.Color
import android.os.Build
import android.view.View
import android.view.ViewGroup
import android.view.WindowManager
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.WindowInsetsControllerCompat
import androidx.core.view.updatePadding
import kotlin.math.max

/**
 * Draws the screen behind the status bar and navigation bar (required on Android 15+) and then
 * pushes content back out of the way:
 *   - views tagged "header" get extra top padding, so their gradient flows behind the status bar
 *   - views tagged "bottom" (or the root, if there are none) get extra bottom padding for the gesture bar
 *   - horizontal system bar / display cutout insets are applied so landscape notches and side nav bars never clip content
 *   - the on-screen keyboard also lifts the bottom of the screen
 */
object EdgeToEdge {

    fun apply(activity: Activity, lightNavigationBar: Boolean = true) {
        val window = activity.window
        WindowCompat.setDecorFitsSystemWindows(window, false)
        window.statusBarColor = Color.TRANSPARENT
        window.navigationBarColor = Color.TRANSPARENT

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            window.isStatusBarContrastEnforced = false
            window.isNavigationBarContrastEnforced = false
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
            val lp = window.attributes
            lp.layoutInDisplayCutoutMode = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_ALWAYS
            } else {
                WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_SHORT_EDGES
            }
            window.attributes = lp
        }

        val content = activity.findViewById<ViewGroup>(android.R.id.content)
        val root = content.getChildAt(0) ?: return

        val controller = WindowInsetsControllerCompat(window, root)
        controller.isAppearanceLightStatusBars = false          // white clock/icons on the teal header
        controller.isAppearanceLightNavigationBars = lightNavigationBar

        val headers = ArrayList<View>()
        val bottoms = ArrayList<View>()
        val bottomFixed = ArrayList<View>()
        collect(root, headers, "header")
        collect(root, bottoms, "bottom")
        collect(root, bottomFixed, "bottom_fixed")

        val headerBaseTop = headers.map { it.paddingTop }
        val bottomBase = bottoms.map { it.paddingBottom }
        val bottomFixedBase = bottomFixed.map { it.paddingBottom }
        val rootBaseTop = root.paddingTop
        val rootBaseLeft = root.paddingLeft
        val rootBaseRight = root.paddingRight
        val rootBaseBottom = root.paddingBottom

        // Pre-apply system insets synchronously before first frame draw to eliminate vertical jump
        val initialBarsTop = computeInitialTopInset(activity, root)
        val initialBarsBottom = computeInitialBottomInset(activity, root)

        if (initialBarsTop > 0) {
            if (headers.isEmpty()) {
                root.updatePadding(top = rootBaseTop + initialBarsTop)
            } else {
                headers.forEachIndexed { i, view -> view.updatePadding(top = headerBaseTop[i] + initialBarsTop) }
            }
        }
        if (initialBarsBottom > 0) {
            bottomFixed.forEachIndexed { i, view -> view.updatePadding(bottom = bottomFixedBase[i] + initialBarsBottom) }
            if (bottoms.isEmpty() && bottomFixed.isEmpty()) {
                root.updatePadding(bottom = rootBaseBottom + initialBarsBottom)
            } else {
                bottoms.forEachIndexed { i, view -> view.updatePadding(bottom = bottomBase[i] + initialBarsBottom) }
            }
        }

        ViewCompat.setOnApplyWindowInsetsListener(root) { _, insets ->
            val bars = insets.getInsets(
                WindowInsetsCompat.Type.systemBars() or WindowInsetsCompat.Type.displayCutout()
            )
            val keyboard = insets.getInsets(WindowInsetsCompat.Type.ime())
            val bottomInset = max(bars.bottom, keyboard.bottom)

            if (headers.isEmpty()) {
                root.updatePadding(top = rootBaseTop + bars.top)
            } else {
                headers.forEachIndexed { i, view -> view.updatePadding(top = headerBaseTop[i] + bars.top) }
            }

            // Keep all content safe from landscape cutouts and side navigation bars
            root.updatePadding(
                left = rootBaseLeft + bars.left,
                right = rootBaseRight + bars.right
            )

            bottomFixed.forEachIndexed { i, view -> view.updatePadding(bottom = bottomFixedBase[i] + bars.bottom) }

            if (bottoms.isEmpty() && bottomFixed.isEmpty()) {
                root.updatePadding(bottom = rootBaseBottom + bottomInset)
            } else {
                bottoms.forEachIndexed { i, view -> view.updatePadding(bottom = bottomBase[i] + bottomInset) }
            }
            insets
        }
        ViewCompat.requestApplyInsets(root)
    }

    private fun computeInitialTopInset(activity: Activity, root: View): Int {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            runCatching {
                val windowMetrics = activity.windowManager.currentWindowMetrics
                val insets = WindowInsetsCompat.toWindowInsetsCompat(windowMetrics.windowInsets, root)
                val top = insets.getInsets(
                    WindowInsetsCompat.Type.systemBars() or WindowInsetsCompat.Type.displayCutout()
                ).top
                if (top > 0) return top
            }
        }
        val resId = activity.resources.getIdentifier("status_bar_height", "dimen", "android")
        return if (resId > 0) activity.resources.getDimensionPixelSize(resId) else 0
    }

    private fun computeInitialBottomInset(activity: Activity, root: View): Int {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            runCatching {
                val windowMetrics = activity.windowManager.currentWindowMetrics
                val insets = WindowInsetsCompat.toWindowInsetsCompat(windowMetrics.windowInsets, root)
                val bottom = insets.getInsets(
                    WindowInsetsCompat.Type.systemBars() or WindowInsetsCompat.Type.displayCutout()
                ).bottom
                if (bottom > 0) return bottom
            }
        }
        val resId = activity.resources.getIdentifier("navigation_bar_height", "dimen", "android")
        return if (resId > 0) activity.resources.getDimensionPixelSize(resId) else 0
    }

    private fun collect(view: View, out: MutableList<View>, tag: String) {
        if (view.tag == tag) out.add(view)
        if (view is ViewGroup) {
            for (i in 0 until view.childCount) collect(view.getChildAt(i), out, tag)
        }
    }
}
