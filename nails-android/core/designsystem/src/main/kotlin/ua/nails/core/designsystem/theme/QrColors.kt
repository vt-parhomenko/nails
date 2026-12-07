package ua.nails.core.designsystem.theme

import androidx.compose.runtime.Immutable
import androidx.compose.ui.graphics.Color
import ua.nails.core.model.ColorSchemeName

/**
 * Colors of the QR code on the screen and of the printable picture (plan 1.4.10): always dark modules on a light
 * ground from the light palette of the scheme, whatever the mode — scanners expect dark on light, and the picture is
 * printed on white paper.
 */
@Immutable
data class QrColors(
    val background: Color,
    val modules: Color,
    /** The caption under the code («Онлайн-запис · …»). */
    val caption: Color,
    /** The link under the caption. */
    val address: Color,
)

fun qrColors(name: ColorSchemeName): QrColors {
    val light = nailsColorScheme(name, dark = false)
    return QrColors(
        background = light.surfaceContainerLowest,
        modules = light.onSurface,
        caption = light.onSurface,
        address = light.onSurfaceVariant,
    )
}
