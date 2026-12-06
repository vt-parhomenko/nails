package ua.nails.core.designsystem.theme

import androidx.compose.material3.darkColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.ui.graphics.Color

// Palette of the booking prototype (violet accent, ink text, lavender surfaces). The visual design
// will be replaced later (specification "Дизайн"): change colors here, not in screens.

internal val LightColors = lightColorScheme(
    primary = Color(0xFF6A4FC4),
    onPrimary = Color(0xFFFFFFFF),
    primaryContainer = Color(0xFFE6DEFF),
    onPrimaryContainer = Color(0xFF21005E),
    secondary = Color(0xFF675F78),
    onSecondary = Color(0xFFFFFFFF),
    secondaryContainer = Color(0xFFE6E1F0),
    onSecondaryContainer = Color(0xFF1F1A2B),
    tertiary = Color(0xFF8E55B8),
    onTertiary = Color(0xFFFFFFFF),
    tertiaryContainer = Color(0xFFF3DAFF),
    onTertiaryContainer = Color(0xFF320047),
    error = Color(0xFFC42B4B),
    onError = Color(0xFFFFFFFF),
    errorContainer = Color(0xFFFFD9DC),
    onErrorContainer = Color(0xFF40000F),
    background = Color(0xFFF8F6FD),
    onBackground = Color(0xFF1F1A2B),
    surface = Color(0xFFF8F6FD),
    onSurface = Color(0xFF1F1A2B),
    surfaceVariant = Color(0xFFE6E1F0),
    onSurfaceVariant = Color(0xFF675F78),
    surfaceContainerLowest = Color(0xFFFFFFFF),
    surfaceContainerLow = Color(0xFFFFFFFF),
    surfaceContainer = Color(0xFFF3F0FA),
    surfaceContainerHigh = Color(0xFFEFECF5),
    surfaceContainerHighest = Color(0xFFE3DEED),
    outline = Color(0xFF9E97AE),
    outlineVariant = Color(0xFFE6E1F0),
)

internal val DarkColors = darkColorScheme(
    primary = Color(0xFFCBBEFF),
    onPrimary = Color(0xFF34138F),
    primaryContainer = Color(0xFF4C32A6),
    onPrimaryContainer = Color(0xFFE6DEFF),
    secondary = Color(0xFFCBC3DC),
    onSecondary = Color(0xFF332D41),
    secondaryContainer = Color(0xFF4A4458),
    onSecondaryContainer = Color(0xFFE6E1F0),
    tertiary = Color(0xFFE2B6FF),
    onTertiary = Color(0xFF4F1A72),
    error = Color(0xFFFF8A80),
    onError = Color(0xFF5C2B2E),
    errorContainer = Color(0xFF8C1D35),
    onErrorContainer = Color(0xFFFFD9DC),
    background = Color(0xFF151220),
    onBackground = Color(0xFFE6E1F0),
    surface = Color(0xFF151220),
    onSurface = Color(0xFFE6E1F0),
    surfaceVariant = Color(0xFF494456),
    onSurfaceVariant = Color(0xFFCBC3DC),
    outline = Color(0xFF948DA3),
    outlineVariant = Color(0xFF494456),
)
