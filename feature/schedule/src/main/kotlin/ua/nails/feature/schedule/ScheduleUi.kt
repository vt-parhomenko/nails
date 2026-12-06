package ua.nails.feature.schedule

import androidx.annotation.StringRes
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.items
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.KeyboardArrowRight
import androidx.compose.material.icons.filled.Notifications
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.ListItem
import androidx.compose.material3.ListItemDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.AppointmentSource
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.CancelReason
import ua.nails.core.model.StaffMember

/** Status label of an appointment; confirmed (the usual state) has none in lists. */
@StringRes
internal fun AppointmentStatus.labelRes(): Int? = when (this) {
    AppointmentStatus.Pending -> R.string.today_status_pending
    AppointmentStatus.Completed -> R.string.today_status_completed
    AppointmentStatus.Cancelled -> R.string.today_status_cancelled
    AppointmentStatus.Declined -> R.string.today_status_declined
    AppointmentStatus.NoShow -> R.string.today_status_no_show
    AppointmentStatus.Confirmed, AppointmentStatus.Unknown -> null
}

/** Status in the details, confirmed included. */
@StringRes
internal fun AppointmentStatus.fullLabelRes(): Int = labelRes() ?: when (this) {
    AppointmentStatus.Confirmed -> R.string.status_confirmed
    else -> R.string.status_unknown
}

@Composable
internal fun AppointmentStatus.labelColor(): Color = when (this) {
    AppointmentStatus.Pending -> MaterialTheme.colorScheme.tertiary
    AppointmentStatus.Cancelled, AppointmentStatus.Declined, AppointmentStatus.NoShow -> MaterialTheme.colorScheme.error
    else -> MaterialTheme.colorScheme.onSurfaceVariant
}

@StringRes
internal fun AppointmentSource.labelRes(): Int = when (this) {
    AppointmentSource.Web -> R.string.source_web
    AppointmentSource.TelegramMiniApp -> R.string.source_telegram_mini_app
    AppointmentSource.TelegramChat -> R.string.source_telegram_chat
    AppointmentSource.Viber -> R.string.source_viber
    AppointmentSource.Instagram -> R.string.source_instagram
    AppointmentSource.StaffApp -> R.string.source_staff_app
    AppointmentSource.StaffVoice -> R.string.source_staff_voice
    AppointmentSource.WebAdmin -> R.string.source_web_admin
    AppointmentSource.Unknown -> R.string.source_unknown
}

/** `src` of the link the client came from (architecture 10.10). */
@StringRes
internal fun referralLabelRes(src: String): Int? = when (src) {
    "qr" -> R.string.referral_qr
    "link" -> R.string.referral_link
    "ig" -> R.string.referral_ig
    "tg" -> R.string.referral_tg
    else -> null
}

@StringRes
internal fun cancelledByLabelRes(actor: String): Int = when (actor) {
    "staff" -> R.string.cancelled_by_staff
    "master_agent" -> R.string.cancelled_by_agent
    "client_web", "client_tg_app", "client_agent" -> R.string.cancelled_by_client
    "system" -> R.string.cancelled_by_system
    "ops" -> R.string.cancelled_by_ops
    else -> R.string.cancelled_by_unknown
}

@StringRes
internal fun cancelReasonLabelRes(reason: String): Int? = when (reason) {
    CancelReason.ClientCancelled.apiValue -> R.string.cancel_reason_client
    CancelReason.MasterUnavailable.apiValue -> R.string.cancel_reason_master
    CancelReason.Other.apiValue -> R.string.cancel_reason_other
    "undo" -> R.string.cancel_reason_undo
    else -> null
}

/** Studio owner's chips «Усі / Олена / Ірина…» (architecture 10.4, 10.8). */
@Composable
internal fun StaffFilterChips(
    staff: List<StaffMember>,
    selected: String?,
    onSelect: (String?) -> Unit,
    modifier: Modifier = Modifier,
) {
    val spacing = NailsTheme.spacing
    LazyRow(
        modifier = modifier
            .fillMaxWidth()
            .testTag(TAG_STAFF_CHIPS),
        contentPadding = PaddingValues(horizontal = spacing.medium),
        horizontalArrangement = Arrangement.spacedBy(spacing.small),
    ) {
        item {
            FilterChip(selected = selected == null, onClick = { onSelect(null) }, label = { Text(stringResource(R.string.staff_all)) })
        }
        items(staff, key = { it.id }) { member ->
            FilterChip(
                selected = selected == member.id,
                onClick = { onSelect(member.id) },
                label = { Text(member.displayName.ifBlank { stringResource(R.string.staff_unnamed) }) },
            )
        }
    }
}

/** «Очікують підтвердження (N)» over the day (architecture 10.4); opens "Записи" with that filter. */
@Composable
internal fun PendingBanner(count: Int, onClick: () -> Unit, modifier: Modifier = Modifier) {
    Surface(
        color = MaterialTheme.colorScheme.tertiaryContainer,
        contentColor = MaterialTheme.colorScheme.onTertiaryContainer,
        modifier = modifier
            .fillMaxWidth()
            .clickable(onClick = onClick)
            .testTag(TAG_PENDING_BANNER),
    ) {
        ListItem(
            colors = ListItemDefaults.colors(containerColor = Color.Transparent),
            leadingContent = { Icon(Icons.Filled.Notifications, contentDescription = null) },
            trailingContent = { Icon(Icons.AutoMirrored.Filled.KeyboardArrowRight, contentDescription = null) },
        ) {
            Text(stringResource(R.string.pending_banner, count))
        }
    }
}

internal const val TAG_STAFF_CHIPS = "schedule_staff_chips"
internal const val TAG_PENDING_BANNER = "schedule_pending_banner"
