package ua.nails.feature.schedule

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.assisted.Assisted
import dagger.assisted.AssistedFactory
import dagger.assisted.AssistedInject
import dagger.hilt.android.lifecycle.HiltViewModel
import java.time.Clock
import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import ua.nails.core.data.AppointmentsRepository
import ua.nails.core.data.SchedulePreferencesRepository
import ua.nails.core.data.ServicesRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.calendar.CalendarRepository
import ua.nails.core.data.calendar.CalendarSlotsRepository
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Cached
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.DayView
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.TenantUi
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

sealed interface DayContent {
    data object Loading : DayContent
    data class Loaded(val timeline: DayTimeline) : DayContent
    data class Failed(val error: UserError) : DayContent
}

data class DayUiState(
    val content: DayContent = DayContent.Loading,
    /** Pull-to-refresh indicator: only for a reload the master asked for, over content already on screen. */
    val isRefreshing: Boolean = false,
    /** When the shown day was loaded from the server (offline banner). */
    val updatedAt: Instant? = null,
    /** The slot grid (plan 1.4.13) when it is the chosen view and the day is loaded. */
    val grid: DayGrid? = null,
)

/** Loading of one day in this screen's life. */
data class DayLoad(
    val inFlight: Boolean = false,
    val byUser: Boolean = false,
    val error: UserError? = null,
)

data class TodayUiState(
    /** Date of the pager's middle page; fixed for the life of the screen. Null until the session is read. */
    val anchor: LocalDate? = null,
    val today: LocalDate? = null,
    val zone: ZoneId? = null,
    val tenantUi: TenantUi = TenantUi.Solo,
    /** Last loaded days from the local cache (architecture 10.7). */
    val cached: Map<LocalDate, Cached<CalendarDay>> = emptyMap(),
    val loads: Map<LocalDate, DayLoad> = emptyMap(),
    /** Master chip of the studio owner (architecture 10.4); null — all masters. */
    val staffFilter: String? = null,
    /** Moves while the screen is visible, so past appointments change their look. */
    val now: Instant = Instant.EPOCH,
    /** Pending appointments from today on (the banner "Очікують підтвердження"); null — not known yet. */
    val pendingCount: Int? = null,
    /** «Сітка» or «Список» (plan 1.4.13): the setting of this device. */
    val dayView: DayView = DayView.Default,
    /** The last GET /calendar/slots of each day: in memory only, it is live state (architecture 7.24). */
    val slots: Map<LocalDate, CalendarSlots> = emptyMap(),
    val slotLoads: Map<LocalDate, SlotLoad> = emptyMap(),
    /** The reference service the master chose for the grid; null — each master's shortest online service. */
    val slotServiceId: String? = null,
    /** Services to choose from for the grid: active main ones and combos. */
    val slotServices: List<Service> = emptyList(),
    /** The last known grid step and service length of each master: the grid keeps its cells while offline. */
    val knownSteps: Map<String, KnownStep> = emptyMap(),
) {
    fun day(date: LocalDate): DayUiState {
        val cachedDay = cached[date]
        val load = loads[date]
        val content = when {
            cachedDay != null -> DayContent.Loaded(buildTimeline(cachedDay.value, staffFilter, now, isToday = date == today))
            load?.error != null && !load.inFlight -> DayContent.Failed(load.error)
            else -> DayContent.Loading
        }
        val grid = if (dayView == DayView.Grid && cachedDay != null && zone != null) {
            buildDayGrid(
                day = cachedDay.value,
                zone = zone,
                staffFilter = staffFilter,
                slots = slots[date],
                load = slotLoads[date],
                now = now,
                knownSteps = knownSteps,
                chosenServiceId = slotServiceId,
            )
        } else {
            null
        }
        return DayUiState(
            content = content,
            isRefreshing = load?.inFlight == true && load.byUser && cachedDay != null,
            updatedAt = cachedDay?.fetchedAt,
            grid = grid,
        )
    }
}

/** One-time effects (architecture 10.2: through a Channel). */
sealed interface TodayEffect {
    /** A reload failed while the old day stays on screen. */
    data class ShowError(val error: UserError) : TodayEffect
}

/**
 * "Сьогодні" and a day opened from the week: the day pager over the cached calendar (architecture 10.4, 10.7).
 * The shown day comes from the cache at once and is reloaded online: when it is shown for the first time, when the
 * screen becomes visible (tab switch, back from another screen, app in the foreground), on pull-to-refresh and on
 * [RefreshCoordinator] signals while visible (network back, Mercure, FCM). [initialDate] null — anchored on today.
 *
 * In the grid view (plan 1.4.13) every reload of a day also reads its free slots (GET /calendar/slots), which stay in
 * memory only. When the calendar of a day and its slots come with different `calendar_version` (an own change, an
 * event, a booking in between), the older one is read again; the slots of the shown day are also re-read when they
 * are older than [SLOTS_MAX_AGE] ("open for clients" depends on the time).
 */
@HiltViewModel(assistedFactory = TodayViewModel.Factory::class)
class TodayViewModel @AssistedInject constructor(
    @Assisted private val initialDate: LocalDate?,
    private val sessions: SessionRepository,
    private val calendar: CalendarRepository,
    private val appointments: AppointmentsRepository,
    private val refreshes: RefreshCoordinator,
    private val clock: Clock,
    private val slotsRepository: CalendarSlotsRepository,
    private val services: ServicesRepository,
    private val preferences: SchedulePreferencesRepository,
) : ViewModel() {

    @AssistedFactory
    interface Factory {
        fun create(initialDate: LocalDate?): TodayViewModel
    }

    private val _state = MutableStateFlow(TodayUiState(now = clock.instant()))
    val state: StateFlow<TodayUiState> = _state.asStateFlow()

    private val _effects = Channel<TodayEffect>(Channel.BUFFERED)
    val effects: Flow<TodayEffect> = _effects.receiveAsFlow()

    private var shownDate: LocalDate? = null
    private var visibleJob: Job? = null
    private var pendingJob: Job? = null
    private val slotJobs = mutableMapOf<LocalDate, Job>()
    private var servicesJob: Job? = null

    /** The (calendar, slots) versions of a day already re-read once: a mismatch is followed once per pair. */
    private val reconciled = mutableMapOf<LocalDate, Pair<Long, Long>>()

    init {
        viewModelScope.launch {
            sessions.session.filterNotNull().collect { session ->
                val today = LocalDate.now(clock.withZone(session.timeZone))
                _state.update {
                    val filter = it.staffFilter?.takeIf { id -> session.tenantUi.staff.any { member -> member.id == id } }
                    it.copy(
                        anchor = it.anchor ?: initialDate ?: today,
                        today = today,
                        zone = session.timeZone,
                        tenantUi = session.tenantUi,
                        staffFilter = filter,
                    )
                }
            }
        }
        viewModelScope.launch {
            val anchor = _state.map { it.anchor }.filterNotNull().first()
            // The cache keeps only a few weeks, so the whole pager range is a small query.
            calendar.observeCached(anchor.minusDays(DAYS_EACH_SIDE.toLong()), anchor.plusDays(DAYS_EACH_SIDE.toLong()))
                .collect { cached ->
                    _state.update { it.copy(cached = cached) }
                    // An own change (AppointmentsRepository re-reads the day) or an event: the slots may be older now.
                    shownDate?.let(::reconcile)
                }
        }
        viewModelScope.launch {
            preferences.dayView.collect { view ->
                val before = _state.value.dayView
                _state.update { it.copy(dayView = view) }
                if (view == DayView.Grid && before != DayView.Grid) shownDate?.let { date -> if (date !in _state.value.slots) loadSlots(date) }
            }
        }
    }

    /** The pager settled on [date]: reload it the first time it is shown; failed days are retried. */
    fun onDayShown(date: LocalDate) {
        shownDate = date
        val load = _state.value.loads[date]
        if (load == null || load.error != null && !load.inFlight) {
            load(date, byUser = false)
        } else if (isGrid() && date !in _state.value.slots && _state.value.slotLoads[date]?.inFlight != true) {
            loadSlots(date)
        } else {
            reconcile(date)
        }
    }

    /** Pull-to-refresh or "Повторити". Keeps the cached day on screen while loading. */
    fun refresh(date: LocalDate) {
        load(date, byUser = true)
        loadPendingCount()
    }

    /** Master chip of the studio owner; null — all masters. */
    fun selectStaff(staffId: String?) {
        _state.update { it.copy(staffFilter = staffId) }
        loadPendingCount()
    }

    /** «Сітка» / «Список»: stored on the device; the grid reads the slots of the shown day. */
    fun selectDayView(view: DayView) {
        _state.update { it.copy(dayView = view) }
        viewModelScope.launch { preferences.setDayView(view) }
        if (view == DayView.Grid) {
            shownDate?.let { if (it !in _state.value.slots) loadSlots(it) }
            loadSlotServices()
        }
    }

    /** Another reference service for "open for clients" of every master; null — each one's shortest online one. */
    fun selectSlotService(serviceId: String?) {
        if (serviceId == _state.value.slotServiceId) return
        slotJobs.values.forEach { it.cancel() }
        slotJobs.clear()
        reconciled.clear()
        _state.update { it.copy(slotServiceId = serviceId, slots = emptyMap(), slotLoads = emptyMap()) }
        shownDate?.let(::loadSlots)
    }

    /**
     * The screen is on screen (its composable started): reload the shown day and the pending count, follow
     * refresh signals and move "now" once a minute.
     */
    fun onVisible() {
        _state.update { it.copy(now = clock.instant()) }
        shownDate?.let { load(it, byUser = false) }
        loadPendingCount()
        if (isGrid()) loadSlotServices()
        if (visibleJob?.isActive == true) return
        visibleJob = viewModelScope.launch {
            launch {
                while (true) {
                    delay(NOW_TICK_MS)
                    _state.update { it.copy(now = clock.instant()) }
                    refreshOldSlots()
                }
            }
            refreshes.signals.collect { signal ->
                val date = shownDate ?: return@collect
                if (signal.scope.affectsCalendar(date, date)) load(date, byUser = false)
                if (signal.scope.affectsCalendar(date, date.plusDays(PENDING_AHEAD_DAYS))) loadPendingCount()
            }
        }
    }

    /** Another screen or tab covers this one, or the app went to the background. */
    fun onHidden() {
        visibleJob?.cancel()
        visibleJob = null
    }

    /** Re-computes "today" (the app may stay open past midnight). */
    fun onResume() {
        val zone = _state.value.zone ?: return
        _state.update { it.copy(today = LocalDate.now(clock.withZone(zone)), now = clock.instant()) }
    }

    private fun isGrid() = _state.value.dayView == DayView.Grid

    private fun load(date: LocalDate, byUser: Boolean) {
        if (isGrid()) loadSlots(date)
        val current = _state.value.loads[date]
        if (current?.inFlight == true) {
            // Already loading: just show the indicator the master asked for.
            if (byUser && !current.byUser) _state.update { it.withLoad(date, current.copy(byUser = true)) }
            return
        }
        _state.update { it.withLoad(date, DayLoad(inFlight = true, byUser = byUser)) }
        viewModelScope.launch {
            val error = (calendar.refresh(date, date) as? ApiResult.Failure)?.error
            _state.update { it.withLoad(date, DayLoad(error = error?.toUserError())) }
            // Offline is told by the banner, 401 and 426 by the whole app; other failures over a cached day here.
            if (error != null && date in _state.value.cached && error.isWorthAMessage()) {
                _effects.send(TodayEffect.ShowError(error.toUserError()))
            }
            reconcile(date)
        }
    }

    /** GET /calendar/slots of [date]; a newer call replaces one in flight (another service, a newer change). */
    private fun loadSlots(date: LocalDate) {
        slotJobs.remove(date)?.cancel()
        val serviceId = _state.value.slotServiceId
        _state.update { it.copy(slotLoads = it.slotLoads + (date to (it.slotLoads[date] ?: SlotLoad()).copy(inFlight = true))) }
        slotJobs[date] = viewModelScope.launch {
            when (val result = slotsRepository.slots(date, date, serviceId)) {
                is ApiResult.Success -> {
                    _state.update {
                        it.copy(
                            slots = it.slots + (date to result.value),
                            slotLoads = it.slotLoads + (date to SlotLoad()),
                            knownSteps = it.knownSteps + knownSteps(result.value, date),
                        )
                    }
                    slotJobs.remove(date)
                    reconcile(date)
                }
                is ApiResult.Failure -> {
                    slotJobs.remove(date)
                    val error = result.error
                    if (serviceId != null && error.rejectsService()) {
                        // The chosen service is gone or not for these masters any more: back to each one's own.
                        selectSlotService(null)
                        return@launch
                    }
                    _state.update {
                        it.copy(slotLoads = it.slotLoads + (date to SlotLoad(error = error.toUserError(), offline = error is ApiError.Network)))
                    }
                }
            }
        }
    }

    /**
     * The calendar of [date] and its slots came with different `calendar_version`: read the older one again, once per
     * pair of versions (a change in between makes a new pair, so this ends when nothing changes any more).
     */
    private fun reconcile(date: LocalDate) {
        if (!isGrid()) return
        val state = _state.value
        val slots = state.slots[date] ?: return
        val day = state.cached[date]?.value ?: return
        if (slots.calendarVersion == day.calendarVersion) return
        if (state.slotLoads[date]?.inFlight == true || state.loads[date]?.inFlight == true) return
        val versions = day.calendarVersion to slots.calendarVersion
        if (reconciled[date] == versions) return
        reconciled[date] = versions
        if (slots.calendarVersion < day.calendarVersion) loadSlots(date) else load(date, byUser = false)
    }

    /** "Open for clients" moves with time (minimum lead, compaction): re-read the shown day's slots now and then. */
    private fun refreshOldSlots() {
        if (!isGrid()) return
        val date = shownDate ?: return
        val slots = _state.value.slots[date] ?: return
        if (_state.value.slotLoads[date]?.inFlight == true) return
        if (Duration.between(slots.asOf.toInstant(), clock.instant()) >= SLOTS_MAX_AGE) loadSlots(date)
    }

    /** Services for «Інша послуга» of the grid: once a screen; failures are silent (the list stays empty). */
    private fun loadSlotServices() {
        if (_state.value.slotServices.isNotEmpty() || servicesJob?.isActive == true) return
        servicesJob = viewModelScope.launch {
            val result = services.services()
            if (result is ApiResult.Success) {
                val choices = result.value.filter { it.isActive && it.kind != ServiceKind.Addon }
                _state.update { it.copy(slotServices = choices) }
            }
        }
    }

    /** Online only: offline the last known count stays (or no banner). Failures are silent: it is a hint. */
    private fun loadPendingCount() {
        val today = _state.value.today ?: return
        if (pendingJob?.isActive == true) pendingJob?.cancel()
        val staffFilter = _state.value.staffFilter
        pendingJob = viewModelScope.launch {
            val result = appointments.appointments(
                from = today.minusDays(PENDING_BEHIND_DAYS),
                to = today.plusDays(PENDING_AHEAD_DAYS),
                statuses = setOf(AppointmentStatus.Pending),
                staffId = staffFilter,
            )
            if (result is ApiResult.Success) _state.update { it.copy(pendingCount = result.value.size) }
        }
    }

    private fun TodayUiState.withLoad(date: LocalDate, load: DayLoad) = copy(loads = loads + (date to load))

    private fun ApiError.isWorthAMessage() =
        this !is ApiError.Network && this !is ApiError.Unauthorized && this !is ApiError.UpdateRequired

    /** 422 `errors.service` / `errors.addons` of GET /calendar/slots (architecture 7.24). */
    private fun ApiError.rejectsService(): Boolean {
        val http = this as? ApiError.Http ?: return false
        if (http.status != HTTP_UNPROCESSABLE) return false
        val fields = http.problem?.fieldErrors.orEmpty()
        return "service" in fields || "addons" in fields
    }

    internal companion object {
        const val NOW_TICK_MS = 60_000L

        /** Older slots of the shown day are read again on the next minute tick. */
        val SLOTS_MAX_AGE: Duration = Duration.ofMinutes(10)

        /**
         * Pending appointments are counted in one request of 366 days (the server limit): a month back (a request
         * nobody answered still waits) and the rest ahead.
         */
        const val PENDING_BEHIND_DAYS = 30L
        const val PENDING_AHEAD_DAYS = 335L

        private const val HTTP_UNPROCESSABLE = 422
    }
}
