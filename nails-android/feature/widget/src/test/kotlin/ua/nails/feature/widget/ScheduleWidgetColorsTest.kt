package ua.nails.feature.widget

import androidx.glance.color.DayNightColorProvider
import org.junit.Assert.assertEquals
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.nailsColorScheme
import ua.nails.core.model.Appearance
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.model.ThemeMode

/** The widget takes the scheme and mode chosen in «Налаштування» (plan 1.4.12), not colors of its own. */
@RunWith(RobolectricTestRunner::class)
class ScheduleWidgetColorsTest {
    @Test
    fun everySchemeAndModeGivesTheAppsPalettes() {
        for (scheme in ColorSchemeName.entries) {
            val light = nailsColorScheme(scheme, dark = false)
            val dark = nailsColorScheme(scheme, dark = true)
            for (mode in ThemeMode.entries) {
                val colors = widgetColors(Appearance(scheme, mode))
                val (day, night) = when (mode) {
                    ThemeMode.System -> light to dark
                    ThemeMode.Light -> light to light
                    ThemeMode.Dark -> dark to dark
                }
                val surface = colors.surface as DayNightColorProvider
                val primary = colors.primary as DayNightColorProvider
                val onSurface = colors.onSurface as DayNightColorProvider
                assertEquals("$scheme $mode surface", day.surface, surface.getColor(isNightMode = false))
                assertEquals("$scheme $mode surface", night.surface, surface.getColor(isNightMode = true))
                assertEquals("$scheme $mode primary", day.primary, primary.getColor(isNightMode = false))
                assertEquals("$scheme $mode primary", night.primary, primary.getColor(isNightMode = true))
                assertEquals("$scheme $mode onSurface", night.onSurface, onSurface.getColor(isNightMode = true))
            }
        }
    }
}
