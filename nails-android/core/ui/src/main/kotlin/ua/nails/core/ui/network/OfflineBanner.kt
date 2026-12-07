package ua.nails.core.ui.network

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Warning
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.ui.R
import ua.nails.core.ui.format.UkFormats

/**
 * «Немає зв’язку · оновлено о 14:32» over cached content (architecture 10.7). [updatedAt] is when the shown data was
 * loaded; null when nothing is cached yet.
 */
@Composable
fun OfflineBanner(
    updatedAt: Instant?,
    zone: ZoneId,
    today: LocalDate,
    modifier: Modifier = Modifier,
) {
    val text = when (updatedAt) {
        null -> stringResource(R.string.offline)
        else -> {
            val moment = updatedAt.atZone(zone)
            val time = UkFormats.time(moment)
            if (moment.toLocalDate() == today) {
                stringResource(R.string.offline_updated_at, time)
            } else {
                stringResource(R.string.offline_updated_on, UkFormats.dayMonth(moment.toLocalDate(), today), time)
            }
        }
    }
    Surface(
        color = MaterialTheme.colorScheme.secondaryContainer,
        contentColor = MaterialTheme.colorScheme.onSecondaryContainer,
        modifier = modifier
            .fillMaxWidth()
            .testTag(TAG_OFFLINE_BANNER)
            .semantics { liveRegion = LiveRegionMode.Polite },
    ) {
        Row(
            modifier = Modifier.padding(horizontal = NailsTheme.spacing.medium, vertical = NailsTheme.spacing.small),
            horizontalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small),
            verticalAlignment = Alignment.CenterVertically,
        ) {
            Icon(Icons.Filled.Warning, contentDescription = null)
            Text(text, style = MaterialTheme.typography.bodyMedium)
        }
    }
}

const val TAG_OFFLINE_BANNER = "offline_banner"
