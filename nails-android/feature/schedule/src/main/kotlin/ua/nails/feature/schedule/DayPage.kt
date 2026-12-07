package ua.nails.feature.schedule

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.ListItem
import androidx.compose.material3.ListItemDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedCard
import androidx.compose.material3.Text
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.tooling.preview.Preview
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.Phase
import ua.nails.core.model.StaffDay
import ua.nails.core.model.TenantUi
import ua.nails.core.model.TimeSpan
import ua.nails.core.ui.appointment.labelColor
import ua.nails.core.ui.appointment.labelRes
import ua.nails.core.ui.error.text
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.tenant.LocalTenantUi

/**
 * One day of the pager (architecture 10.4): working hours, then appointments, breaks and free time in time order
 * with a "now" line today, and pull-to-refresh. A tap on an appointment opens its details (also offline: they show
 * the cached block); a tap on free time books it — only online ([canEdit]).
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun DayPage(
    day: DayUiState,
    zone: ZoneId,
    onRefresh: () -> Unit,
    modifier: Modifier = Modifier,
    canEdit: Boolean = true,
    onAppointmentClick: (CalendarAppointment) -> Unit = {},
    onFreeClick: (TimelineItem.Free) -> Unit = {},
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
                    text = content.error.text(),
                    actionLabel = stringResource(R.string.today_retry),
                    onAction = onRefresh,
                )
            }
            is DayContent.Loaded -> {
                val timeline = content.timeline
                val spacing = NailsTheme.spacing
                val tenantUi = LocalTenantUi.current
                LazyColumn(
                    modifier = Modifier.fillMaxSize(),
                    // The last rows stay reachable above the "Новий запис" button.
                    contentPadding = PaddingValues(
                        start = spacing.medium,
                        top = spacing.medium,
                        end = spacing.medium,
                        bottom = spacing.medium + spacing.fabClearance,
                    ),
                    verticalArrangement = Arrangement.spacedBy(spacing.small),
                ) {
                    timeline.workingHours?.takeIf { it.isNotEmpty() }?.let { hours ->
                        item(key = "hours") { WorkingHours(hours, zone) }
                    }
                    if (timeline.isEmpty) {
                        item(key = "empty") {
                            StateMessage(
                                text = stringResource(if (timeline.isDayOff) R.string.today_day_off else R.string.today_empty),
                            )
                        }
                    }
                    items(if (timeline.isEmpty) emptyList() else timeline.items, key = { it.key }) { item ->
                        when (item) {
                            is TimelineItem.Booked -> AppointmentCard(
                                appointment = item.appointment,
                                phase = item.phase,
                                zone = zone,
                                tenantUi = tenantUi,
                                onClick = { onAppointmentClick(item.appointment) },
                            )
                            is TimelineItem.Break -> BreakRow(item, zone)
                            is TimelineItem.Free -> FreeRow(item, zone, enabled = canEdit, onClick = { onFreeClick(item) })
                            is TimelineItem.Now -> NowLine(item.at, zone)
                        }
                    }
                }
            }
        }
    }
}

/** Pull-to-refresh needs scrollable content even for loading, empty and error states. */
@Composable
internal fun ScrollableCenter(content: @Composable () -> Unit) {
    Box(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState()),
        contentAlignment = Alignment.TopCenter,
    ) {
        Box(Modifier.padding(top = NailsTheme.spacing.extraLarge)) { content() }
    }
}

@Composable
private fun WorkingHours(hours: List<TimeSpan>, zone: ZoneId) {
    val text = stringResource(
        R.string.today_working_hours,
        hours.joinToString(", ") { "${UkFormats.time(it.start, zone)}–${UkFormats.time(it.end, zone)}" },
    )
    Text(
        text = text,
        style = MaterialTheme.typography.bodyMedium,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
        modifier = Modifier.testTag(TAG_WORKING_HOURS),
    )
}

/**
 * One appointment block: standard Material 3 [ListItem] in an outlined card (architecture 1.5). Past appointments
 * are muted, the one in progress is highlighted, so the master sees at a glance what is left today. The studio
 * owner sees whose appointment it is (architecture 10.8); price and phone are in the details.
 */
@Composable
internal fun AppointmentCard(
    appointment: CalendarAppointment,
    zone: ZoneId,
    tenantUi: TenantUi,
    modifier: Modifier = Modifier,
    phase: Phase = Phase.Upcoming,
    onClick: (() -> Unit)? = null,
) {
    val start = UkFormats.time(appointment.startsAt, zone)
    val end = UkFormats.time(appointment.endsAt, zone)
    val timeDescription = stringResource(R.string.today_time_range_a11y, start, end)
    val phaseDescription = when (phase) {
        Phase.Past -> stringResource(R.string.phase_past)
        Phase.Current -> stringResource(R.string.phase_current)
        Phase.Upcoming -> null
    }
    val master = if (tenantUi.showsStudioControls) tenantUi.staffName(appointment.staffId) else null
    // Muted with the secondary text color, not with transparency: text keeps WCAG AA contrast in every color
    // scheme (plan 1.4.12; 60 % alpha dropped it to about 3:1).
    val muted = phase == Phase.Past || appointment.status.isInactive
    val mutedText = MaterialTheme.colorScheme.onSurfaceVariant
    OutlinedCard(
        colors = when {
            phase == Phase.Current -> CardDefaults.outlinedCardColors(containerColor = MaterialTheme.colorScheme.primaryContainer)
            muted -> CardDefaults.outlinedCardColors(contentColor = mutedText)
            else -> CardDefaults.outlinedCardColors()
        },
        modifier = modifier
            .fillMaxWidth()
            .then(if (onClick != null) Modifier.clickable(onClick = onClick) else Modifier)
            .semantics { if (phaseDescription != null) stateDescription = phaseDescription }
            .testTag(TAG_APPOINTMENT_PREFIX + appointment.id),
    ) {
        ListItem(
            colors = if (muted) {
                ListItemDefaults.colors(
                    containerColor = Color.Transparent,
                    headlineColor = mutedText,
                    leadingIconColor = mutedText,
                    overlineColor = mutedText,
                    supportingColor = mutedText,
                )
            } else {
                ListItemDefaults.colors(containerColor = Color.Transparent)
            },
            overlineContent = master?.let { name -> { Text(name) } },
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
                    if (appointment.serviceNames.isNotEmpty()) Text(appointment.serviceNames.joinToString(", "))
                    val label = appointment.status.labelRes() ?: if (phase == Phase.Current) R.string.phase_current else null
                    label?.let {
                        Text(
                            text = stringResource(it),
                            style = MaterialTheme.typography.labelLarge,
                            color = if (appointment.status.labelRes() != null) appointment.status.labelColor() else MaterialTheme.colorScheme.primary,
                        )
                    }
                }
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
private fun BreakRow(item: TimelineItem.Break, zone: ZoneId) {
    Text(
        text = stringResource(R.string.today_break, UkFormats.time(item.start, zone), UkFormats.time(item.end, zone)),
        style = MaterialTheme.typography.bodyMedium,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
        modifier = Modifier
            .fillMaxWidth()
            .padding(horizontal = NailsTheme.spacing.medium, vertical = NailsTheme.spacing.extraSmall),
    )
}

/** Free time: a tap opens the new appointment form at its start (online only). */
@Composable
private fun FreeRow(item: TimelineItem.Free, zone: ZoneId, enabled: Boolean, onClick: () -> Unit) {
    val text = stringResource(R.string.today_free, UkFormats.time(item.start, zone), UkFormats.time(item.end, zone))
    ListItem(
        colors = ListItemDefaults.colors(containerColor = Color.Transparent),
        leadingContent = if (enabled) {
            { Icon(Icons.Filled.Add, contentDescription = null) }
        } else {
            null
        },
        supportingContent = if (enabled) {
            { Text(stringResource(R.string.today_free_book)) }
        } else {
            null
        },
        modifier = Modifier
            .fillMaxWidth()
            .clickable(enabled = enabled, onClick = onClick)
            .testTag(TAG_FREE_PREFIX + item.start.toLocalTime()),
    ) {
        Text(text, color = if (enabled) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

@Composable
private fun NowLine(at: Instant, zone: ZoneId) {
    val time = UkFormats.time(at.atZone(zone))
    Row(
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small),
        modifier = Modifier
            .fillMaxWidth()
            .testTag(TAG_NOW),
    ) {
        Text(
            text = stringResource(R.string.today_now, time),
            style = MaterialTheme.typography.labelLarge,
            color = MaterialTheme.colorScheme.primary,
        )
        HorizontalDivider(color = MaterialTheme.colorScheme.primary, modifier = Modifier.weight(1f))
    }
}

internal const val TAG_DAY = "today_day"
internal const val TAG_NOW = "today_now"
internal const val TAG_WORKING_HOURS = "today_working_hours"
internal const val TAG_APPOINTMENT_PREFIX = "appointment_"
internal const val TAG_FREE_PREFIX = "free_"

@Preview(showBackground = true)
@Composable
private fun DayPagePreview() {
    val zone = ZoneId.of("Europe/Kyiv")
    val date = LocalDate.of(2026, 12, 7)
    fun at(hour: Int, minute: Int = 0) = date.atTime(hour, minute).atZone(zone).toOffsetDateTime()
    fun block(id: String, hour: Int, client: String?, services: List<String>, status: AppointmentStatus) = CalendarAppointment(
        id = id,
        staffId = "s1",
        status = status,
        startsAt = at(hour),
        endsAt = at(hour + 1, 30),
        bufferBeforeMin = 0,
        bufferAfterMin = 15,
        clientName = client,
        serviceNames = services,
    )
    val day = CalendarDay(
        date,
        listOf(
            StaffDay(
                staffId = "s1",
                workIntervals = listOf(TimeSpan(at(9), at(13)), TimeSpan(at(14), at(18))),
                breaks = listOf(TimeSpan(at(13), at(14))),
                appointments = listOf(
                    block("1", 9, "Олена", listOf("Манікюр з покриттям", "Дизайн"), AppointmentStatus.Confirmed),
                    block("2", 15, null, listOf("Педикюр"), AppointmentStatus.Pending),
                ),
            ),
        ),
    )
    NailsTheme {
        DayPage(
            day = DayUiState(content = DayContent.Loaded(buildTimeline(day, null, at(11).toInstant(), isToday = true))),
            zone = zone,
            onRefresh = {},
        )
    }
}
