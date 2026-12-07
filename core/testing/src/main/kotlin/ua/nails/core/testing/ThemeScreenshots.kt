package ua.nails.core.testing

import android.graphics.Bitmap
import androidx.compose.material3.ColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.graphics.toArgb
import androidx.compose.ui.graphics.toPixelMap
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.junit4.ComposeContentTestRule
import androidx.compose.ui.test.onRoot
import java.io.File
import org.junit.Assert.assertTrue
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.designsystem.theme.nailsColorScheme
import ua.nails.core.model.ColorSchemeName

/**
 * Screenshot test of a screen in every color scheme, light and dark (plan 1.4.12).
 *
 * The theme is switched in place, in one composition, the way the setting does it (no restart). After every switch
 * the screen is captured and checked: the most common pixel is the scheme's [background], and [accent] — a role the
 * screen must show (a filled button, the FAB, the selected radio button) — is on screen. A screen that keeps its
 * colors or draws a hard-coded one fails. PNGs go to `build/outputs/screenshots/<name>/` of the module for review
 * (CI uploads them). There are no reference images to compare with: renders on a developer's Mac and on the Linux
 * runner differ in font antialiasing, so pixel-exact goldens would fail for no reason.
 *
 * Needs Robolectric with native graphics: `@GraphicsMode(GraphicsMode.Mode.NATIVE)` on the test class.
 */
fun ComposeContentTestRule.assertDrawnInEveryScheme(
    name: String,
    background: ColorScheme.() -> Color = { this.background },
    accent: (ColorScheme.() -> Color)? = null,
    capture: ComposeContentTestRule.() -> SemanticsNodeInteraction = { onRoot() },
    content: @Composable () -> Unit,
) {
    var shown by mutableStateOf(ColorSchemeName.Default to false)
    setContent {
        val (scheme, dark) = shown
        NailsTheme(colorScheme = scheme, darkTheme = dark, content = content)
    }
    val failures = mutableListOf<String>()
    for (scheme in ColorSchemeName.entries) {
        for (dark in listOf(false, true)) {
            shown = scheme to dark
            waitForIdle()
            val image = capture().captureToImage()
            val label = "${scheme.key}-${if (dark) "dark" else "light"}"
            save(image, name, label)
            val colors = nailsColorScheme(scheme, dark)
            val counts = image.colorCounts()
            val expectedBackground = colors.background()
            val dominant = image.mostCommonColor(counts)
            if (dominant != expectedBackground) {
                failures += "$label: most common color ${dominant.hex()}, expected background ${expectedBackground.hex()}"
            }
            accent?.let { role ->
                val expected = colors.role()
                val found = counts[expected] ?: 0
                if (found < MIN_ACCENT_PIXELS) failures += "$label: accent ${expected.hex()} has $found pixels"
            }
        }
    }
    assertTrue("$name is not drawn in every scheme:\n" + failures.joinToString("\n"), failures.isEmpty())
}

/** The color of most pixels: the background of a screen drawn in a theme. */
fun ImageBitmap.mostCommonColor(counts: Map<Color, Int> = colorCounts()): Color = counts.maxBy { it.value }.key

private fun ImageBitmap.colorCounts(): Map<Color, Int> {
    val pixels = toPixelMap()
    val counts = HashMap<Color, Int>()
    for (x in 0 until pixels.width) {
        for (y in 0 until pixels.height) counts.merge(pixels[x, y], 1, Int::plus)
    }
    return counts
}

/** Saves what this node draws to `build/outputs/screenshots/<name>/<label>.png` of the module for review, without checks. */
fun SemanticsNodeInteraction.saveScreenshot(name: String, label: String) = save(captureToImage(), name, label)

private fun save(image: ImageBitmap, name: String, label: String) {
    val dir = File("build/outputs/screenshots/$name").apply { mkdirs() }
    File(dir, "$label.png").outputStream().use { image.asAndroidBitmap().compress(Bitmap.CompressFormat.PNG, PNG_QUALITY, it) }
}

private fun Color.hex(): String = "#%08X".format(toArgb())

/** A filled button or a FAB has thousands of such pixels; the inner dot of a radio button — a few hundred. */
private const val MIN_ACCENT_PIXELS = 40
private const val PNG_QUALITY = 100
