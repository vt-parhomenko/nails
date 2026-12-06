package ua.nails.core.designsystem.theme

import androidx.compose.material3.ColorScheme
import androidx.compose.ui.graphics.Color
import kotlin.math.max
import kotlin.math.min
import kotlin.math.pow
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.model.ColorSchemeName

/**
 * Palette test of plan 1.4.12: in every color scheme, light and dark, text has at least WCAG AA contrast (4.5:1)
 * with every background it is drawn on, and borders of controls at least 3:1 (WCAG 1.4.11).
 */
class ColorSchemesTest {
    private val variants = ColorSchemeName.entries.flatMap { name -> listOf(false, true).map { dark -> name to dark } }

    /** Every surface a screen, card, sheet, dialog or bar can have. */
    private val surfaces: List<Pair<String, ColorScheme.() -> Color>> = listOf(
        "background" to { background },
        "surface" to { surface },
        "surfaceDim" to { surfaceDim },
        "surfaceBright" to { surfaceBright },
        "surfaceContainerLowest" to { surfaceContainerLowest },
        "surfaceContainerLow" to { surfaceContainerLow },
        "surfaceContainer" to { surfaceContainer },
        "surfaceContainerHigh" to { surfaceContainerHigh },
        "surfaceContainerHighest" to { surfaceContainerHighest },
        "surfaceVariant" to { surfaceVariant },
    )

    /** Colors used for text right on surfaces: body, secondary text, links and text buttons, statuses, errors. */
    private val textOnSurfaces: List<Pair<String, ColorScheme.() -> Color>> = listOf(
        "onSurface" to { onSurface },
        "onSurfaceVariant" to { onSurfaceVariant },
        "onBackground" to { onBackground },
        "primary" to { primary },
        "tertiary" to { tertiary },
        "error" to { error },
    )

    /** Text color → its own container (buttons, chips, cards, snackbar, banners). */
    private val pairs: List<Triple<String, ColorScheme.() -> Color, ColorScheme.() -> Color>> = listOf(
        Triple("onPrimary/primary", { onPrimary }, { primary }),
        Triple("onPrimaryContainer/primaryContainer", { onPrimaryContainer }, { primaryContainer }),
        Triple("onSecondary/secondary", { onSecondary }, { secondary }),
        Triple("onSecondaryContainer/secondaryContainer", { onSecondaryContainer }, { secondaryContainer }),
        Triple("onTertiary/tertiary", { onTertiary }, { tertiary }),
        Triple("onTertiaryContainer/tertiaryContainer", { onTertiaryContainer }, { tertiaryContainer }),
        Triple("onError/error", { onError }, { error }),
        Triple("onErrorContainer/errorContainer", { onErrorContainer }, { errorContainer }),
        Triple("inverseOnSurface/inverseSurface", { inverseOnSurface }, { inverseSurface }),
        Triple("inversePrimary/inverseSurface", { inversePrimary }, { inverseSurface }),
        Triple("onPrimaryFixed/primaryFixed", { onPrimaryFixed }, { primaryFixed }),
        Triple("onPrimaryFixed/primaryFixedDim", { onPrimaryFixed }, { primaryFixedDim }),
        Triple("onPrimaryFixedVariant/primaryFixed", { onPrimaryFixedVariant }, { primaryFixed }),
        Triple("onPrimaryFixedVariant/primaryFixedDim", { onPrimaryFixedVariant }, { primaryFixedDim }),
        Triple("onSecondaryFixed/secondaryFixed", { onSecondaryFixed }, { secondaryFixed }),
        Triple("onSecondaryFixedVariant/secondaryFixedDim", { onSecondaryFixedVariant }, { secondaryFixedDim }),
        Triple("onTertiaryFixed/tertiaryFixed", { onTertiaryFixed }, { tertiaryFixed }),
        Triple("onTertiaryFixedVariant/tertiaryFixedDim", { onTertiaryFixedVariant }, { tertiaryFixedDim }),
    )

    @Test
    fun textHasAtLeastAaContrastInEverySchemeAndMode() {
        val failures = buildList {
            for ((name, dark) in variants) {
                val scheme = nailsColorScheme(name, dark)
                for ((text, fg) in textOnSurfaces) {
                    for ((surface, bg) in surfaces) {
                        val ratio = contrast(scheme.fg(), scheme.bg())
                        if (ratio < AA_TEXT) add("$name dark=$dark $text/$surface ${"%.2f".format(ratio)}")
                    }
                }
                for ((pair, fg, bg) in pairs) {
                    val ratio = contrast(scheme.fg(), scheme.bg())
                    if (ratio < AA_TEXT) add("$name dark=$dark $pair ${"%.2f".format(ratio)}")
                }
            }
        }
        assertTrue("Below WCAG AA 4.5:1:\n" + failures.joinToString("\n"), failures.isEmpty())
    }

    @Test
    fun borderOfControlsHasAtLeastThreeToOneInEverySchemeAndMode() {
        val failures = buildList {
            for ((name, dark) in variants) {
                val scheme = nailsColorScheme(name, dark)
                // Outlined fields, buttons and cards sit on surfaces and containers, not on surfaceVariant.
                for ((surface, bg) in surfaces.filter { it.first != "surfaceVariant" }) {
                    val ratio = contrast(scheme.outline, scheme.bg())
                    if (ratio < AA_NON_TEXT) add("$name dark=$dark outline/$surface ${"%.2f".format(ratio)}")
                }
            }
        }
        assertTrue("Below WCAG 1.4.11 3:1:\n" + failures.joinToString("\n"), failures.isEmpty())
    }

    @Test
    fun newUserGetsVioletAndEverySchemeLooksDifferent() {
        assertEquals(ColorSchemeName.Violet, ColorSchemeName.Default)
        val primaries = variants.map { (name, dark) -> nailsColorScheme(name, dark).primary }
        assertEquals("every scheme and mode has its own primary", primaries.size, primaries.toSet().size)
        for (name in ColorSchemeName.entries) {
            assertNotEquals("$name light and dark", nailsColorScheme(name, false).surface, nailsColorScheme(name, true).surface)
        }
    }

    @Test
    fun defaultVioletIsTheHueOfTheBookingPage() {
        // The accent of the booking prototype and the default landing accent: #7b5bd6, hue ≈ 255° in HSV.
        val primary = nailsColorScheme(ColorSchemeName.Violet, dark = false).primary
        val hue = hsvHue(primary)
        assertTrue("violet primary hue $hue", hue in 245f..275f)
    }

    private fun contrast(a: Color, b: Color): Double {
        val la = luminance(a)
        val lb = luminance(b)
        return (max(la, lb) + 0.05) / (min(la, lb) + 0.05)
    }

    /** WCAG 2.x relative luminance of an opaque sRGB color. */
    private fun luminance(color: Color): Double {
        assertEquals("palette colors are opaque", 1f, color.alpha)
        fun channel(c: Float): Double = if (c <= 0.04045f) c / 12.92 else ((c + 0.055) / 1.055).pow(2.4)
        return 0.2126 * channel(color.red) + 0.7152 * channel(color.green) + 0.0722 * channel(color.blue)
    }

    private fun hsvHue(color: Color): Float {
        val r = color.red
        val g = color.green
        val b = color.blue
        val maxC = maxOf(r, g, b)
        val delta = maxC - minOf(r, g, b)
        if (delta == 0f) return 0f
        val hue = when (maxC) {
            r -> 60 * (((g - b) / delta) % 6)
            g -> 60 * (((b - r) / delta) + 2)
            else -> 60 * (((r - g) / delta) + 4)
        }
        return if (hue < 0) hue + 360 else hue
    }

    private companion object {
        const val AA_TEXT = 4.5
        const val AA_NON_TEXT = 3.0
    }
}
