package ua.nails.core.designsystem.component

import androidx.compose.foundation.layout.size
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.LocalContentColor
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import ua.nails.core.designsystem.theme.NailsTheme

/** Small progress indicator to show inside a button instead of its label while an action runs. */
@Composable
fun ButtonProgress(modifier: Modifier = Modifier) {
    CircularProgressIndicator(
        modifier = modifier.size(NailsTheme.spacing.buttonProgressSize),
        strokeWidth = NailsTheme.spacing.buttonProgressStroke,
        color = LocalContentColor.current,
    )
}
