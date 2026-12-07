package ua.nails.feature.schedule

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.pager.HorizontalPager
import androidx.compose.foundation.pager.rememberPagerState
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.automirrored.filled.KeyboardArrowLeft
import androidx.compose.material.icons.automirrored.filled.KeyboardArrowRight
import androidx.compose.material.icons.automirrored.filled.List
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.Share
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ExtendedFloatingActionButton
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.PlainTooltip
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SegmentedButton
import androidx.compose.material3.SegmentedButtonDefaults
import androidx.compose.material3.SingleChoiceSegmentedButtonRow
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TooltipAnchorPosition
import androidx.compose.material3.TooltipBox
import androidx.compose.material3.TooltipDefaults
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.rememberTooltipState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextOverflow
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleResumeEffect
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.temporal.ChronoUnit
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import kotlinx.coroutines.launch
import ua.nails.core.designsystem.icon.NailsIcons
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.AgentContext
import ua.nails.core.model.DayView
import ua.nails.core.ui.agent.ReportAgentContext
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.navigation.AppointmentFormKey
import ua.nails.core.ui.navigation.AppointmentKey
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.navigation.ShareKey
import ua.nails.core.ui.navigation.WorkScheduleKey
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner
import ua.nails.core.ui.tenant.LocalTenantUi

/** Pages on each side of the anchor day: about two years of swiping. */
internal const val DAYS_EACH_SIDE = 365
internal const val PAGE_COUNT = DAYS_EACH_SIDE * 2 + 1
internal const val CENTER_PAGE = DAYS_EACH_SIDE

internal fun LocalDate.pageOf(date: LocalDate): Int =
    (CENTER_PAGE + ChronoUnit.DAYS.between(this, date)).toInt().coerceIn(0, PAGE_COUNT - 1)

internal fun LocalDate.dateOf(page: Int): LocalDate = plusDays((page - CENTER_PAGE).toLong())

/**
 * "Сьогодні" ([date] null, the tab root) or a day opened from the week ([date], with "back"): the same screen,
 * the pager anchored on that day.
 */
@Composable
fun TodayRoute(date: LocalDate? = null) {
    val viewModel = hiltViewModel<TodayViewModel, TodayViewModel.Factory>(creationCallback = { it.create(date) })
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    // Visible = composed (top of the current tab) and the app in the foreground (architecture 10.7).
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { viewModel.onHidden() }
    }
    LifecycleResumeEffect(viewModel) {
        viewModel.onResume()
        onPauseOrDispose { }
    }
    TodayScreen(
        state = state,
        effects = viewModel.effects,
        onDayShown = viewModel::onDayShown,
        onRefresh = viewModel::refresh,
        onSelectStaff = viewModel::selectStaff,
        onSelectDayView = viewModel::selectDayView,
        onSelectSlotService = viewModel::selectSlotService,
        isDayOpenedFromWeek = date != null,
        actions = TodayActions(
            onBack = { navigator.goBack() },
            onOpenWeek = { shown -> navigator.navigate(WeekKey(shown.toString())) },
            onOpenAppointments = { filter -> navigator.navigate(AppointmentsKey(filter)) },
            onOpenAppointment = { id -> navigator.navigate(AppointmentKey(id)) },
            onShare = { navigator.navigate(ShareKey) },
            onNewAppointment = { shown, free ->
                navigator.navigate(
                    AppointmentFormKey(
                        date = shown.toString(),
                        time = free?.start?.atZoneSameInstant(state.zone ?: free.start.offset)?.toLocalTime()?.toString(),
                        staffId = free?.staffId ?: state.staffFilter,
                    ),
                )
            },
            onBookSlot = { shown, start, staffId ->
                navigator.navigate(
                    AppointmentFormKey(
                        date = shown.toString(),
                        time = start.atZoneSameInstant(state.zone ?: start.offset).toLocalTime().toString(),
                        staffId = staffId,
                    ),
                )
            },
            onOpenSchedule = { navigator.navigate(WorkScheduleKey) },
        ),
    )
}

/** Where the day screen leads (architecture 10.4). */
data class TodayActions(
    val onBack: () -> Unit = {},
    val onOpenWeek: (LocalDate) -> Unit = {},
    val onOpenAppointments: (AppointmentsFilter) -> Unit = {},
    val onOpenAppointment: (String) -> Unit = {},
    /** «Поділитись» (architecture 10.10): one button of the app, on the root «Сьогодні»; works offline too. */
    val onShare: () -> Unit = {},
    /** New appointment on the shown day; with the tapped free time when there is one. */
    val onNewAppointment: (LocalDate, TimelineItem.Free?) -> Unit = { _, _ -> },
    /** A seat of the day grid (plan 1.4.13): a new appointment at its start for its master. */
    val onBookSlot: (LocalDate, OffsetDateTime, String) -> Unit = { _, _, _ -> },
    /** A break or time off in the day grid: «Графік роботи». */
    val onOpenSchedule: () -> Unit = {},
)

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun TodayScreen(
    state: TodayUiState,
    onDayShown: (LocalDate) -> Unit,
    onRefresh: (LocalDate) -> Unit,
    effects: Flow<TodayEffect> = emptyFlow(),
    onSelectStaff: (String?) -> Unit = {},
    onSelectDayView: (DayView) -> Unit = {},
    onSelectSlotService: (String?) -> Unit = {},
    isDayOpenedFromWeek: Boolean = false,
    actions: TodayActions = TodayActions(),
) {
    val anchor = state.anchor
    val zone = state.zone
    if (anchor == null || zone == null) {
        Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
        return
    }
    val today = state.today ?: anchor
    val pagerState = rememberPagerState(initialPage = CENTER_PAGE) { PAGE_COUNT }
    val scope = rememberCoroutineScope()
    val shownDate = anchor.dateOf(pagerState.currentPage)
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val canEdit = LocalNetworkStatus.current.canEdit
    val tenantUi = LocalTenantUi.current
    // Pages whose grid runs on under the «Новий запис» button.
    val gridUnderButton = remember { mutableStateMapOf<Int, Boolean>() }
    // The assistant's default date (plan 1.6.1): the day on screen, and the master chosen by the studio owner.
    ReportAgentContext(AgentContext.day(shownDate, today, state.staffFilter))

    LaunchedEffect(pagerState, anchor) {
        snapshotFlow { pagerState.settledPage }.collect { onDayShown(anchor.dateOf(it)) }
    }
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                is TodayEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
            }
        }
    }

    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    if (isDayOpenedFromWeek) {
                        IconButton(onClick = actions.onBack) {
                            Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.back))
                        }
                    }
                },
                title = { DayTitle(date = shownDate, today = today) },
                actions = {
                    // An icon, not a text button: with «Поділитись» (plan 1.4.10) the bar is otherwise too full for the day.
                    if (shownDate != today) {
                        WithTooltip(stringResource(R.string.today_go_today)) {
                            IconButton(
                                onClick = { scope.launch { pagerState.animateScrollToPage(anchor.pageOf(today)) } },
                                modifier = Modifier.testTag(TAG_GO_TODAY),
                            ) { Icon(NailsIcons.Today, contentDescription = stringResource(R.string.today_go_today)) }
                        }
                    }
                    if (!isDayOpenedFromWeek) {
                        TextButton(
                            onClick = { actions.onOpenWeek(shownDate) },
                            modifier = Modifier.testTag(TAG_OPEN_WEEK),
                        ) { Text(stringResource(R.string.today_week)) }
                        // Icons without labels for lack of room: their names show on a long press.
                        WithTooltip(stringResource(R.string.today_appointments_hint)) {
                            IconButton(
                                onClick = { actions.onOpenAppointments(AppointmentsFilter.Upcoming) },
                                modifier = Modifier.testTag(TAG_OPEN_APPOINTMENTS),
                            ) {
                                Icon(Icons.AutoMirrored.Filled.List, contentDescription = stringResource(R.string.appointments_title))
                            }
                        }
                        WithTooltip(stringResource(R.string.today_share_hint)) {
                            IconButton(onClick = actions.onShare, modifier = Modifier.testTag(TAG_SHARE)) {
                                Icon(Icons.Filled.Share, contentDescription = stringResource(R.string.today_share))
                            }
                        }
                    }
                },
            )
        },
        floatingActionButton = {
            // Offline the app only reads (architecture 10.7): no booking button at all.
            // With its words: the most frequent action of the app must not be a bare «+». Over tiles of the grid it
            // folds to the «+» (its name on a long press and for TalkBack) and unfolds when the grid ends above it.
            if (canEdit) {
                val label = stringResource(R.string.new_appointment)
                val expanded = state.dayView != DayView.Grid || gridUnderButton[pagerState.currentPage] != true
                WithTooltip(label) {
                    ExtendedFloatingActionButton(
                        onClick = { actions.onNewAppointment(shownDate, null) },
                        icon = { Icon(Icons.Filled.Add, contentDescription = if (expanded) null else label) },
                        text = { Text(label) },
                        expanded = expanded,
                        modifier = Modifier.testTag(TAG_NEW_APPOINTMENT),
                    )
                }
            }
        },
        snackbarHost = { SnackbarHost(snackbars) },
    ) { padding ->
        Column(
            modifier = Modifier
                .padding(padding)
                .fillMaxSize(),
        ) {
            if (!LocalNetworkStatus.current.isOnline) {
                OfflineBanner(updatedAt = state.day(shownDate).updatedAt, zone = zone, today = today)
            }
            state.pendingCount?.takeIf { it > 0 }?.let { count ->
                PendingBanner(count = count, onClick = { actions.onOpenAppointments(AppointmentsFilter.Pending) })
            }
            DayViewToggle(
                selected = state.dayView,
                onSelect = onSelectDayView,
                // Swiping between days is not obvious: the arrows do the same.
                onPrevious = { scope.launch { pagerState.animateScrollToPage((pagerState.currentPage - 1).coerceAtLeast(0)) } },
                onNext = { scope.launch { pagerState.animateScrollToPage((pagerState.currentPage + 1).coerceAtMost(PAGE_COUNT - 1)) } },
            )
            if (tenantUi.showsStudioControls && tenantUi.staff.size > 1) {
                StaffFilterChips(staff = tenantUi.staff, selected = state.staffFilter, onSelect = onSelectStaff)
            }
            HorizontalPager(
                state = pagerState,
                modifier = Modifier
                    .fillMaxSize()
                    .testTag(TAG_PAGER),
                key = { it },
            ) { page ->
                val date = anchor.dateOf(page)
                if (state.dayView == DayView.Grid) {
                    SlotGridPage(
                        day = state.day(date),
                        zone = zone,
                        onRefresh = { onRefresh(date) },
                        canEdit = canEdit,
                        services = state.slotServices,
                        actions = SlotGridActions(
                            onAppointment = actions.onOpenAppointment,
                            onBook = { start, staffId -> actions.onBookSlot(date, start, staffId) },
                            onOpenSchedule = actions.onOpenSchedule,
                            onSelectService = onSelectSlotService,
                            onContentUnderButton = { gridUnderButton[page] = it },
                        ),
                    )
                } else {
                    DayPage(
                        day = state.day(date),
                        zone = zone,
                        onRefresh = { onRefresh(date) },
                        canEdit = canEdit,
                        onAppointmentClick = { actions.onOpenAppointment(it.id) },
                        onFreeClick = { actions.onNewAppointment(date, it) },
                    )
                }
            }
        }
    }
}

/**
 * «Сітка» / «Список» (plan 1.4.13): the grid is the main view, the list of appointments the second one; on its sides
 * the previous and the next day.
 */
@Composable
private fun DayViewToggle(selected: DayView, onSelect: (DayView) -> Unit, onPrevious: () -> Unit, onNext: () -> Unit) {
    val views = listOf(DayView.Grid to R.string.day_view_grid, DayView.List to R.string.day_view_list)
    Row(
        verticalAlignment = Alignment.CenterVertically,
        modifier = Modifier
            .fillMaxWidth()
            .padding(horizontal = NailsTheme.spacing.extraSmall),
    ) {
        IconButton(onClick = onPrevious, modifier = Modifier.testTag(TAG_PREVIOUS_DAY)) {
            Icon(Icons.AutoMirrored.Filled.KeyboardArrowLeft, contentDescription = stringResource(R.string.form_previous_day))
        }
        SingleChoiceSegmentedButtonRow(
            modifier = Modifier
                .weight(1f)
                .testTag(TAG_DAY_VIEW),
        ) {
            views.forEachIndexed { index, (view, label) ->
                SegmentedButton(
                    selected = view == selected,
                    onClick = { onSelect(view) },
                    shape = SegmentedButtonDefaults.itemShape(index = index, count = views.size),
                    modifier = Modifier.testTag(TAG_DAY_VIEW + "_" + view.key),
                ) { Text(stringResource(label)) }
            }
        }
        IconButton(onClick = onNext, modifier = Modifier.testTag(TAG_NEXT_DAY)) {
            Icon(Icons.AutoMirrored.Filled.KeyboardArrowRight, contentDescription = stringResource(R.string.form_next_day))
        }
    }
}

/** The name of an icon-only button on a long press (Material 3 plain tooltip). */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun WithTooltip(label: String, content: @Composable () -> Unit) {
    TooltipBox(
        positionProvider = TooltipDefaults.rememberTooltipPositionProvider(TooltipAnchorPosition.Below),
        tooltip = { PlainTooltip { Text(label) } },
        state = rememberTooltipState(),
        content = content,
    )
}

@Composable
private fun DayTitle(date: LocalDate, today: LocalDate) {
    val relative = when (ChronoUnit.DAYS.between(today, date)) {
        0L -> stringResource(R.string.today_title_today)
        1L -> stringResource(R.string.today_title_tomorrow)
        -1L -> stringResource(R.string.today_title_yesterday)
        else -> UkFormats.weekday(date)
    }
    Column {
        Text(relative, style = MaterialTheme.typography.titleLarge, maxLines = 1, overflow = TextOverflow.Ellipsis)
        Text(
            text = UkFormats.dayMonth(date, today),
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
        )
    }
}

internal const val TAG_PAGER = "today_pager"
internal const val TAG_GO_TODAY = "today_go_today"
internal const val TAG_OPEN_WEEK = "today_open_week"
internal const val TAG_OPEN_APPOINTMENTS = "today_open_appointments"
internal const val TAG_NEW_APPOINTMENT = "today_new_appointment"
internal const val TAG_SHARE = "today_share"
internal const val TAG_DAY_VIEW = "today_day_view"
internal const val TAG_PREVIOUS_DAY = "today_previous_day"
internal const val TAG_NEXT_DAY = "today_next_day"
