package ua.nails.feature.schedule

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ListItem
import androidx.compose.material3.ListItemDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedCard
import androidx.compose.material3.Text
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.tooling.preview.Preview
import java.time.OffsetDateTime
import java.time.ZoneId
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Money

/** One day of the pager: list of appointments with pull-to-refresh. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun DayPage(
    day: DayUiState,
    zone: ZoneId,
    onRefresh: () -> Unit,
    modifier: Modifier = Modifier,
) {
    PullToRefreshBox(
        isRefreshing = day.isRefreshing,
        onRefresh = onRefresh,
        modifier = modifier
            .fillMaxSize()
            .testTag(TAG_DAY),
    ) {
        when (val content = day.content) {
            DayContent.Loading -> ScrollableCenter { CircularProgressIndicator() }
            is DayContent.Failed -> ScrollableCenter {
                StateMessage(
                    text = stringResource(content.error.messageRes()),
                    actionLabel = stringResource(R.string.today_retry),
                    onAction = onRefresh,
                )
            }
            is DayContent.Loaded ->
                if (content.appointments.isEmpty()) {
                    ScrollableCenter { StateMessage(text = stringResource(R.string.today_empty)) }
                } else {
                    val spacing = NailsTheme.spacing
                    LazyColumn(
                        modifier = Modifier.fillMaxSize(),
                        contentPadding = PaddingValues(spacing.medium),
                        verticalArrangement = Arrangement.spacedBy(spacing.small),
                    ) {
                        items(content.appointments, key = { it.id }) { AppointmentCard(it, zone) }
                    }
                }
        }
    }
}

/** Pull-to-refresh needs scrollable content even for loading, empty and error states. */
@Composable
private fun ScrollableCenter(content: @Composable () -> Unit) {
    Box(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState()),
        contentAlignment = Alignment.TopCenter,
    ) {
        Box(Modifier.padding(top = NailsTheme.spacing.extraLarge)) { content() }
    }
}

/** One appointment: standard Material 3 [ListItem] in an outlined card (architecture 1.5). */
@Composable
internal fun AppointmentCard(appointment: Appointment, zone: ZoneId, modifier: Modifier = Modifier) {
    val start = DateFormats.time(appointment.startsAt, zone)
    val end = DateFormats.time(appointment.endsAt, zone)
    val timeDescription = stringResource(R.string.today_time_range_a11y, start, end)
    OutlinedCard(
        modifier = modifier
            .fillMaxWidth()
            .alpha(if (appointment.status.isInactive) INACTIVE_ALPHA else 1f),
    ) {
        ListItem(
            colors = ListItemDefaults.colors(containerColor = Color.Transparent),
            leadingContent = {
                Column(modifier = Modifier.clearAndSetSemantics { contentDescription = timeDescription }) {
                    Text(start, style = MaterialTheme.typography.titleMedium)
                    Text(
                        end,
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
            },
            supportingContent = {
                Column {
                    if (appointment.services.isNotEmpty()) Text(appointment.services.joinToString(", "))
                    appointment.status.labelRes()?.let { label ->
                        Text(
                            text = stringResource(label),
                            style = MaterialTheme.typography.labelLarge,
                            color = appointment.status.labelColor(),
                        )
                    }
                }
            },
            trailingContent = appointment.totalPrice?.let { price ->
                { Text(text = price.label(), style = MaterialTheme.typography.titleMedium) }
            },
        ) {
            Text(
                text = appointment.clientName ?: stringResource(R.string.today_client_unknown),
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
            )
        }
    }
}

@Composable
private fun Money.label(): String =
    if (currency == "UAH") {
        stringResource(R.string.today_price_uah, DateFormats.amount(this))
    } else {
        stringResource(R.string.today_price_other, DateFormats.amount(this), currency)
    }

private fun AppointmentStatus.labelRes(): Int? = when (this) {
    AppointmentStatus.Pending -> R.string.today_status_pending
    AppointmentStatus.Completed -> R.string.today_status_completed
    AppointmentStatus.Cancelled -> R.string.today_status_cancelled
    AppointmentStatus.Declined -> R.string.today_status_declined
    AppointmentStatus.NoShow -> R.string.today_status_no_show
    AppointmentStatus.Confirmed, AppointmentStatus.Unknown -> null
}

@Composable
private fun AppointmentStatus.labelColor(): Color = when (this) {
    AppointmentStatus.Pending -> MaterialTheme.colorScheme.tertiary
    AppointmentStatus.Cancelled, AppointmentStatus.Declined, AppointmentStatus.NoShow -> MaterialTheme.colorScheme.error
    else -> MaterialTheme.colorScheme.onSurfaceVariant
}

internal fun DayError.messageRes(): Int = when (this) {
    DayError.Network -> R.string.today_error_network
    DayError.UpdateRequired -> R.string.today_error_update
    DayError.Server -> R.string.today_error_server
}

private const val INACTIVE_ALPHA = 0.6f
internal const val TAG_DAY = "today_day"

@Preview(showBackground = true)
@Composable
private fun DayPagePreview() {
    val start = OffsetDateTime.parse("2026-12-07T10:00:00+02:00")
    NailsTheme {
        DayPage(
            day = DayUiState(
                content = DayContent.Loaded(
                    listOf(
                        Appointment(
                            id = "1",
                            status = AppointmentStatus.Confirmed,
                            startsAt = start,
                            endsAt = start.plusMinutes(90),
                            clientName = "Олена",
                            clientPhone = "+380671234567",
                            services = listOf("Манікюр з покриттям", "Дизайн"),
                            totalPrice = Money(65_000, "UAH"),
                            clientComment = null,
                            staffNote = null,
                        ),
                        Appointment(
                            id = "2",
                            status = AppointmentStatus.Pending,
                            startsAt = start.plusHours(2),
                            endsAt = start.plusHours(3),
                            clientName = null,
                            clientPhone = null,
                            services = listOf("Педикюр"),
                            totalPrice = null,
                            clientComment = null,
                            staffNote = null,
                        ),
                    ),
                ),
            ),
            zone = ZoneId.of("Europe/Kyiv"),
            onRefresh = {},
        )
    }
}
