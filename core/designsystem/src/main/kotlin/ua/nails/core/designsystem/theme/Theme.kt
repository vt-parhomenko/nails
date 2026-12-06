package ua.nails.core.designsystem.theme

import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Shapes
import androidx.compose.material3.Typography
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.ReadOnlyComposable

/**
 * App theme: standard Material 3 components; colors, type, shapes and spacing only from tokens
 * (architecture 1.5). Screens must not hard-code colors, font sizes or dp values.
 */
@Composable
fun NailsTheme(
    darkTheme: Boolean = isSystemInDarkTheme(),
    content: @Composable () -> Unit,
) {
    CompositionLocalProvider(LocalSpacing provides Spacing()) {
        MaterialTheme(
            colorScheme = if (darkTheme) DarkColors else LightColors,
            typography = NailsTypography,
            shapes = NailsShapes,
            content = content,
        )
    }
}

/** Default Material 3 type scale on the system font; replace here when the visual design is ready. */
internal val NailsTypography = Typography()

/** Default Material 3 shapes; replace here when the visual design is ready. */
internal val NailsShapes = Shapes()

object NailsTheme {
    val spacing: Spacing
        @Composable
        @ReadOnlyComposable
        get() = LocalSpacing.current
}
