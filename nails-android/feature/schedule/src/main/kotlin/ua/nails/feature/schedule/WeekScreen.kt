package ua.nails.feature.schedule

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.pager.HorizontalPager
import androidx.compose.foundation.pager.rememberPagerState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.text.style.TextOverflow
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.temporal.ChronoUnit
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import kotlinx.coroutines.launch
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.AgentContext
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.ui.agent.ReportAgentContext
import ua.nails.core.ui.error.text
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner
import ua.nails.core.ui.tenant.LocalTenantUi

internal const val WEEK_PAGE_COUNT = WeekViewModel.WEEKS_EACH_SIDE * 2 + 1
internal const val WEEK_CENTER_PAGE = WeekViewModel.WEEKS_EACH_SIDE

internal fun LocalDate.weekOf(page: Int): LocalDate = plusWeeks((page - WEEK_CENTER_PAGE).toLong())

@Composable
fun WeekRoute(date: LocalDate?) {
    val viewModel = hiltViewModel<WeekViewModel, WeekViewModel.Factory>(creationCallback = { it.create(date) })
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { viewModel.onHidden() }
    }
    WeekScreen(
        state = state,
        effects = viewModel.effects,
        onWeekShown = viewModel::onWeekShown,
        onRefresh = viewModel::refresh,
        onSelectStaff = viewModel::selectStaff,
        onOpenDay = { navigator.navigate(DayKey(it.toString())) },
        onBack = { navigator.goBack() },
    )
}

/** "Тиждень" (architecture 10.4): seven columns with compact blocks, a tap on a day opens it; swipe between weeks. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun WeekScreen(
    state: WeekUiState,
    onWeekShown: (LocalDate) -> Unit,
    onRefresh: (LocalDate) -> Unit,
    effects: Flow<WeekEffect> = emptyFlow(),
    onSelectStaff: (String?) -> Unit = {},
    onOpenDay: (LocalDate) -> Unit = {},
    onBack: () -> Unit = {},
) {
    val anchor = state.anchor
    val zone = state.zone
    if (anchor == null || zone == null) {
        Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
        return
    }
    val today = state.today ?: anchor
    val currentMonday = mondayOf(today)
    val pagerState = rememberPagerState(initialPage = WEEK_CENTER_PAGE) { WEEK_PAGE_COUNT }
    val scope = rememberCoroutineScope()
    val shownMonday = anchor.weekOf(pagerState.currentPage)
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val tenantUi = LocalTenantUi.current
    ReportAgentContext(AgentContext(screen = AgentContext.SCREEN_WEEK, date = shownMonday, staffId = state.staffFilter))

    LaunchedEffect(pagerState, anchor) {
        snapshotFlow { pagerState.settledPage }.collect { onWeekShown(anchor.weekOf(it)) }
    }
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                is WeekEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
            }
        }
    }

    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = onBack) {
                        Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.back))
                    }
                },
                title = {
                    Column {
                        Text(stringResource(R.string.week_title), style = MaterialTheme.typography.titleLarge)
                        Text(
                            text = UkFormats.dateRange(shownMonday, shownMonday.plusDays(DAYS_IN_WEEK - 1), today),
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                },
                actions = {
                    if (shownMonday != currentMonday) {
                        TextButton(
                            onClick = { scope.launch { pagerState.animateScrollToPage(WEEK_CENTER_PAGE + weeksBetween(anchor, currentMonday)) } },
                            modifier = Modifier.testTag(TAG_WEEK_CURRENT),
                        ) { Text(stringResource(R.string.week_current)) }
                    }
                },
            )
        },
        snackbarHost = { SnackbarHost(snackbars) },
    ) { padding ->
        Column(
            modifier = Modifier
                .padding(padding)
                .fillMaxSize(),
        ) {
            if (!LocalNetworkStatus.current.isOnline) {
                OfflineBanner(updatedAt = state.week(shownMonday).updatedAt, zone = zone, today = today)
            }
            if (tenantUi.showsStudioControls && tenantUi.staff.size > 1) {
                StaffFilterChips(staff = tenantUi.staff, selected = state.staffFilter, onSelect = onSelectStaff)
            }
            HorizontalPager(
                state = pagerState,
                modifier = Modifier
                    .fillMaxSize()
                    .testTag(TAG_WEEK_PAGER),
                key = { it },
            ) { page ->
                val monday = anchor.weekOf(page)
                WeekPage(
                    page = state.week(monday),
                    zone = zone,
                    today = today,
                    now = state.now,
                    onRefresh = { onRefresh(monday) },
                    onOpenDay = onOpenDay,
                )
            }
        }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun WeekPage(
    page: WeekPageState,
    zone: ZoneId,
    today: LocalDate,
    now: Instant,
    onRefresh: () -> Unit,
    onOpenDay: (LocalDate) -> Unit,
) {
    PullToRefreshBox(isRefreshing = page.isRefreshing, onRefresh = onRefresh, modifier = Modifier.fillMaxSize()) {
        val scroll = rememberScrollState()
        when (val content = page.content) {
            WeekContent.Loading -> Box(
                Modifier
                    .fillMaxSize()
                    .verticalScroll(scroll),
                contentAlignment = Alignment.TopCenter,
            ) { CircularProgressIndicator(Modifier.padding(top = NailsTheme.spacing.extraLarge)) }
            is WeekContent.Failed -> Box(
                Modifier
                    .fillMaxSize()
                    .verticalScroll(scroll),
            ) {
                StateMessage(text = content.error.text(), actionLabel = stringResource(R.string.today_retry), onAction = onRefresh)
            }
            is WeekContent.Loaded -> BoxWithConstraints(
                Modifier
                    .fillMaxSize()
                    .verticalScroll(scroll),
            ) {
                val spacing = NailsTheme.spacing
                val withNames = maxWidth / content.days.size >= spacing.weekColumnWithNames
                Row(
                    modifier = Modifier
                        .fillMaxWidth()
                        .padding(spacing.extraSmall),
                    horizontalArrangement = Arrangement.spacedBy(spacing.extraSmall),
                ) {
                    content.days.forEach { day ->
                        WeekColumn(
                            day = day,
                            zone = zone,
                            today = today,
                            now = now,
                            withNames = withNames,
                            onClick = { onOpenDay(day.date) },
                            modifier = Modifier.weight(1f),
                        )
                    }
                }
            }
        }
    }
}

@Composable
private fun WeekColumn(
    day: WeekDayColumn,
    zone: ZoneId,
    today: LocalDate,
    now: Instant,
    withNames: Boolean,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
) {
    val spacing = NailsTheme.spacing
    val isToday = day.date == today
    val description = when {
        !day.isLoaded -> stringResource(R.string.week_day_unknown_a11y, UkFormats.weekdayDayMonth(day.date, today))
        day.isDayOff && day.appointments.isEmpty() -> stringResource(R.string.week_day_off_a11y, UkFormats.weekdayDayMonth(day.date, today))
        else -> stringResource(R.string.week_day_a11y, UkFormats.weekdayDayMonth(day.date, today), day.appointments.size)
    }
    Column(
        modifier = modifier
            .heightIn(min = spacing.weekColumnMinHeight)
            .testTag(TAG_WEEK_DAY_PREFIX + day.date)
            .clickable(onClickLabel = stringResource(R.string.week_open_day), onClick = onClick)
            // One spoken summary per day instead of every time in the column.
            .clearAndSetSemantics { contentDescription = description },
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(spacing.extraSmall),
    ) {
        val headerColor = if (isToday) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.onSurfaceVariant
        Text(UkFormats.weekdayShort(day.date), style = MaterialTheme.typography.labelMedium, color = headerColor)
        Text(day.date.dayOfMonth.toString(), style = MaterialTheme.typography.titleMedium, color = headerColor)
        when {
            !day.isLoaded -> Text(stringResource(R.string.week_day_not_loaded), style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
            day.isDayOff && day.appointments.isEmpty() -> Text(
                stringResource(R.string.week_day_off),
                style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
            )
        }
        day.appointments.forEach { WeekBlock(it, zone, now, withNames) }
    }
}

/** A compact appointment block: the start time (and the client on wide columns); past and pending look different. */
@Composable
private fun WeekBlock(appointment: CalendarAppointment, zone: ZoneId, now: Instant, withNames: Boolean) {
    val past = !appointment.endsAt.toInstant().isAfter(now)
    val pending = appointment.status == AppointmentStatus.Pending
    val colors = MaterialTheme.colorScheme
    // Past and inactive ones are muted with neutral colors, not with transparency, so the time keeps WCAG AA
    // contrast in every color scheme (plan 1.4.12).
    val (container, content) = when {
        past || appointment.status.isInactive -> colors.surfaceContainerHighest to colors.onSurfaceVariant
        pending -> colors.tertiaryContainer to colors.onTertiaryContainer
        else -> colors.secondaryContainer to colors.onSecondaryContainer
    }
    Surface(
        shape = MaterialTheme.shapes.small,
        color = container,
        contentColor = content,
        modifier = Modifier.fillMaxWidth(),
    ) {
        Column(Modifier.padding(horizontal = NailsTheme.spacing.extraSmall, vertical = NailsTheme.spacing.extraSmall)) {
            Text(UkFormats.time(appointment.startsAt, zone), style = MaterialTheme.typography.labelMedium, maxLines = 1)
            if (withNames) {
                Text(
                    appointment.clientName ?: stringResource(R.string.today_client_unknown),
                    style = MaterialTheme.typography.labelSmall,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                )
            }
        }
    }
}

private fun weeksBetween(from: LocalDate, to: LocalDate): Int = ChronoUnit.WEEKS.between(from, to).toInt()

internal const val TAG_WEEK_PAGER = "week_pager"
internal const val TAG_WEEK_CURRENT = "week_current"
internal const val TAG_WEEK_DAY_PREFIX = "week_day_"
