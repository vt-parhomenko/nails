package ua.nails.feature.widget

import android.appwidget.AppWidgetHostView
import android.content.Context
import android.graphics.Bitmap
import android.graphics.Canvas
import android.view.View
import androidx.compose.ui.graphics.toArgb
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.DpSize
import androidx.glance.appwidget.compose
import androidx.test.core.app.ApplicationProvider
import java.io.File
import java.time.Clock
import java.time.LocalDate
import java.time.OffsetDateTime
import kotlin.math.roundToInt
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import ua.nails.core.designsystem.theme.nailsColorScheme
import ua.nails.core.model.Appearance
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.model.Session
import ua.nails.core.model.ThemeMode
import ua.nails.core.testing.FakeCalendarRepository
import ua.nails.core.testing.FakeCalendarSlotsRepository
import ua.nails.core.testing.TestDemoDay
import ua.nails.core.testing.TestDemoDay.GRID_DAY
import ua.nails.core.testing.TestDemoDay.KYIV
import ua.nails.core.testing.TestDemoDay.only

/**
 * Screenshots of the real widget (plan 1.4.13: the strip of the day; plan 1.4.12: every color scheme, light and dark)
 * as the launcher draws it — the RemoteViews applied in an AppWidgetHostView and drawn with native graphics, list rows
 * included. The busy day of the demo account (nine appointments, a break, two holes) is "today" at 08:50. PNGs go to
 * `build/outputs/screenshots/widget*` for review; the check is that the widget's background is the scheme's surface
 * and the outline of the seat open for clients is its primary.
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(qualifiers = "uk-w411dp-h891dp-xhdpi")
class ScheduleWidgetScreenshotTest {
    private val context = ApplicationProvider.getApplicationContext<Context>()
    private val now = OffsetDateTime.parse("2026-12-10T08:50:00+02:00").toInstant()
    private val session = MutableStateFlow<Session?>(Session(userName = "Олена", tenantName = "Демо", timeZone = KYIV, key = "k1"))
    private val appearance = MutableStateFlow(Appearance())
    private val calendar = FakeCalendarRepository { now }.apply { seed(TestDemoDay.calendar.getValue(GRID_DAY), at = now) }
    private val slots = FakeCalendarSlotsRepository().apply {
        cached.value = mapOf(GRID_DAY to TestDemoDay.slots.only(GRID_DAY).copy(asOf = OffsetDateTime.parse("2026-12-10T08:45:00+02:00")))
    }
    private val data = object : ScheduleWidgetData {
        override val session = this@ScheduleWidgetScreenshotTest.session
        override val appearance = this@ScheduleWidgetScreenshotTest.appearance
        override val clock: Clock = Clock.fixed(now, KYIV)

        override fun cachedDays(from: LocalDate, to: LocalDate) = calendar.observeCached(from, to)

        override fun cachedSlots(from: LocalDate, to: LocalDate) = slots.observeCached(from, to)
    }
    private val widget = ScheduleWidget { WidgetGraph(data, FakeLinks) }

    @Test
    fun todayWithTheStripInEverySchemeAndMode() = runBlocking {
        val failures = mutableListOf<String>()
        for (scheme in ColorSchemeName.entries) {
            for (dark in listOf(false, true)) {
                appearance.value = Appearance(colorScheme = scheme, themeMode = if (dark) ThemeMode.Dark else ThemeMode.Light)
                val label = "${scheme.key}-${if (dark) "dark" else "light"}"
                val bitmap = draw(FOUR_BY_THREE)
                save(bitmap, "widget", label)
                val colors = nailsColorScheme(scheme, dark)
                val counts = bitmap.colorCounts()
                val dominant = counts.maxBy { it.value }.key
                if (dominant != colors.surface.toArgb()) failures += "$label: most common color ${dominant.hex()}, expected surface"
                if ((counts[colors.primary.toArgb()] ?: 0) < MIN_ACCENT_PIXELS) failures += "$label: no primary outline of the open seat"
            }
        }
        assertTrue(failures.joinToString("\n"), failures.isEmpty())
    }

    @Test
    fun aSmallWidgetStillShowsTheStripFirst() = runBlocking {
        save(draw(THREE_BY_TWO), "widget-small", "violet-light")
        appearance.value = Appearance(themeMode = ThemeMode.Light)
        slots.cached.value = emptyMap()
        save(draw(FOUR_BY_THREE), "widget-no-states", "violet-light")
    }

    private suspend fun draw(size: DpSize): Bitmap {
        val density = context.resources.displayMetrics.density
        val width = (size.width.value * density).roundToInt()
        val height = (size.height.value * density).roundToInt()
        val view = widget.compose(context, size = size).apply(context, AppWidgetHostView(context))
        view.measure(View.MeasureSpec.makeMeasureSpec(width, View.MeasureSpec.EXACTLY), View.MeasureSpec.makeMeasureSpec(height, View.MeasureSpec.EXACTLY))
        view.layout(0, 0, width, height)
        // List rows are laid out on the second pass, as on a launcher.
        view.measure(View.MeasureSpec.makeMeasureSpec(width, View.MeasureSpec.EXACTLY), View.MeasureSpec.makeMeasureSpec(height, View.MeasureSpec.EXACTLY))
        view.layout(0, 0, width, height)
        return Bitmap.createBitmap(width, height, Bitmap.Config.ARGB_8888).also { view.draw(Canvas(it)) }
    }

    private fun Bitmap.colorCounts(): Map<Int, Int> {
        val pixels = IntArray(width * height).also { getPixels(it, 0, width, 0, 0, width, height) }
        return pixels.asList().groupingBy { it }.eachCount()
    }

    private fun save(bitmap: Bitmap, name: String, label: String) {
        val dir = File("build/outputs/screenshots/$name").apply { mkdirs() }
        File(dir, "$label.png").outputStream().use { bitmap.compress(Bitmap.CompressFormat.PNG, PNG_QUALITY, it) }
    }

    private fun Int.hex(): String = "#%08X".format(this)

    private companion object {
        /** A 4 × 3 widget on a phone, and the smallest one the widget allows. */
        val FOUR_BY_THREE = DpSize(Dp(320f), Dp(300f))
        val THREE_BY_TWO = DpSize(Dp(180f), Dp(180f))
        const val MIN_ACCENT_PIXELS = 40
        const val PNG_QUALITY = 100
    }
}
