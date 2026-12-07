package ua.nails.app.debug

import android.annotation.SuppressLint
import android.app.Activity
import android.appwidget.AppWidgetHost
import android.appwidget.AppWidgetManager
import android.content.ComponentName
import android.os.Build
import android.os.Bundle
import android.util.SizeF
import android.view.Gravity
import android.widget.FrameLayout
import android.widget.TextView
import androidx.core.content.edit
import ua.nails.feature.widget.ScheduleWidgetReceiver

/**
 * Debug builds only: hosts the schedule widget (plan 1.4.11) the way a launcher does — a bound app widget id and an
 * AppWidgetHostView — so the real RemoteViews can be seen and screenshotted on a device without touching it:
 * ```
 * adb shell appwidget grantbind --package ua.example.nails.debug
 * adb shell am start -n ua.example.nails.debug/ua.nails.app.debug.WidgetPreviewActivity
 * ```
 * The widget is bound once and kept, as on a home screen; it then gets the same updates as a placed one.
 */
class WidgetPreviewActivity : Activity() {
    private lateinit var host: AppWidgetHost

    // The message is a command for the developer, not interface text.
    @SuppressLint("SetTextI18n")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        host = AppWidgetHost(this, HOST_ID)
        val manager = AppWidgetManager.getInstance(this)
        val provider = ComponentName(this, ScheduleWidgetReceiver::class.java)
        val prefs = getSharedPreferences(PREFS, MODE_PRIVATE)
        var id = prefs.getInt(KEY_ID, AppWidgetManager.INVALID_APPWIDGET_ID)
        if (id == AppWidgetManager.INVALID_APPWIDGET_ID || manager.getAppWidgetInfo(id)?.provider != provider) {
            id = host.allocateAppWidgetId()
            if (!manager.bindAppWidgetIdIfAllowed(id, provider)) {
                host.deleteAppWidgetId(id)
                setContentView(TextView(this).apply { text = "adb shell appwidget grantbind --package $packageName" })
                return
            }
            prefs.edit { putInt(KEY_ID, id) }
        }
        val density = resources.displayMetrics.density
        val width = intent.getIntExtra(EXTRA_WIDTH_DP, DEFAULT_WIDTH_DP)
        val height = intent.getIntExtra(EXTRA_HEIGHT_DP, DEFAULT_HEIGHT_DP)
        val view = host.createView(applicationContext, id, manager.getAppWidgetInfo(id))
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            view.updateAppWidgetSize(Bundle(), listOf(SizeF(width.toFloat(), height.toFloat())))
        } else {
            @Suppress("DEPRECATION")
            view.updateAppWidgetSize(Bundle(), width, height, width, height)
        }
        setContentView(
            FrameLayout(this).apply {
                addView(view, FrameLayout.LayoutParams((width * density).toInt(), (height * density).toInt(), Gravity.CENTER))
            },
        )
    }

    override fun onStart() {
        super.onStart()
        host.startListening()
    }

    override fun onStop() {
        host.stopListening()
        super.onStop()
    }

    private companion object {
        const val HOST_ID = 1411
        const val PREFS = "widget_preview"
        const val KEY_ID = "app_widget_id"
        const val EXTRA_WIDTH_DP = "width"
        const val EXTRA_HEIGHT_DP = "height"

        /** About 4 × 2 cells of a phone launcher. */
        const val DEFAULT_WIDTH_DP = 320
        const val DEFAULT_HEIGHT_DP = 200
    }
}
