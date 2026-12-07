package ua.nails.core.ui.grid

import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.luminance
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.designsystem.theme.nailsColorScheme
import ua.nails.core.model.ColorSchemeName

/**
 * Contrast of the day grid's states (plan 1.4.13): in every color scheme and mode the text of each tile on its
 * container is at least 4.5:1 (WCAG AA), the outline of a free tile at least 3:1 against the screen (WCAG 1.4.11).
 * The same looks draw the day screen and the widget's strip of the day.
 */
class TileLooksTest {
    @Test
    fun everyStateIsReadableInEverySchemeAndMode() {
        val failures = mutableListOf<String>()
        for (name in ColorSchemeName.entries) {
            for (dark in listOf(false, true)) {
                val scheme = nailsColorScheme(name, dark)
                for (look in TileLook.entries) {
                    val colors = look.colors(scheme)
                    val label = "${name.key}-${if (dark) "dark" else "light"} $look"
                    contrast(colors.content, colors.container).let { if (it < TEXT) failures += "$label text %.2f".format(it) }
                    contrast(colors.supporting, colors.container).let { if (it < TEXT) failures += "$label supporting %.2f".format(it) }
                    colors.border?.let { border ->
                        contrast(border, scheme.background).let { if (it < OUTLINE) failures += "$label outline %.2f".format(it) }
                    }
                }
            }
        }
        assertTrue(failures.joinToString("\n"), failures.isEmpty())
    }

    @Test
    fun seatsAreOutlinedAndTakenTilesFilled() {
        val scheme = nailsColorScheme(ColorSchemeName.Default, dark = false)
        listOf(TileLook.Open, TileLook.NotOpen, TileLook.Free, TileLook.Gap).forEach { assertTrue("$it", it.colors(scheme).border != null) }
        listOf(TileLook.Booked, TileLook.Pending, TileLook.Break, TileLook.Past, TileLook.Off).forEach { assertTrue("$it", it.colors(scheme).border == null) }
        assertTrue("open for clients stands out", TileLook.Open.colors(scheme).strongBorder)
        assertTrue("so does the appointment in progress", TileLook.Current.colors(scheme).strongBorder)
    }

    private fun contrast(a: Color, b: Color): Double {
        val (light, dark) = listOf(a.luminance().toDouble(), b.luminance().toDouble()).sortedDescending()
        return (light + 0.05) / (dark + 0.05)
    }

    private companion object {
        const val TEXT = 4.5
        const val OUTLINE = 3.0
    }
}
