package ua.nails.feature.schedule

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import javax.inject.Inject
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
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
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.calendar.CalendarRepository
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.model.Cached
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.TenantUi
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

sealed interface DayContent {
    data object Loading : DayContent
    data class Loaded(val appointments: List<CalendarAppointment>) : DayContent
    data class Failed(val error: UserError) : DayContent
}

data class DayUiState(
    val content: DayContent = DayContent.Loading,
    /** Pull-to-refresh indicator: only for a reload the master asked for, over content already on screen. */
    val isRefreshing: Boolean = false,
    /** When the shown day was loaded from the server (offline banner). */
    val updatedAt: Instant? = null,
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
) {
    fun day(date: LocalDate): DayUiState {
        val cachedDay = cached[date]
        val load = loads[date]
        val content = when {
            cachedDay != null -> DayContent.Loaded(cachedDay.value.appointments)
            load?.error != null && !load.inFlight -> DayContent.Failed(load.error)
            else -> DayContent.Loading
        }
        return DayUiState(
            content = content,
            isRefreshing = load?.inFlight == true && load.byUser && cachedDay != null,
            updatedAt = cachedDay?.fetchedAt,
        )
    }
}

/** One-time effects (architecture 10.2: through a Channel). */
sealed interface TodayEffect {
    /** A reload failed while the old day stays on screen. */
    data class ShowError(val error: UserError) : TodayEffect
}

/**
 * "Сьогодні": the day pager over the cached calendar (architecture 10.4, 10.7). The shown day comes from the
 * cache at once and is reloaded online: when it is shown for the first time, when the screen becomes visible
 * (tab switch, back from another screen, app in the foreground), on pull-to-refresh and on [RefreshCoordinator]
 * signals while visible (network back, Mercure, FCM).
 */
@HiltViewModel
class TodayViewModel @Inject constructor(
    private val sessions: SessionRepository,
    private val calendar: CalendarRepository,
    private val refreshes: RefreshCoordinator,
    private val clock: Clock,
) : ViewModel() {

    private val _state = MutableStateFlow(TodayUiState())
    val state: StateFlow<TodayUiState> = _state.asStateFlow()

    private val _effects = Channel<TodayEffect>(Channel.BUFFERED)
    val effects: Flow<TodayEffect> = _effects.receiveAsFlow()

    private var shownDate: LocalDate? = null
    private var visibleJob: Job? = null

    init {
        viewModelScope.launch {
            sessions.session.filterNotNull().collect { session ->
                val today = LocalDate.now(clock.withZone(session.timeZone))
                _state.update {
                    it.copy(anchor = it.anchor ?: today, today = today, zone = session.timeZone, tenantUi = session.tenantUi)
                }
            }
        }
        viewModelScope.launch {
            val anchor = _state.map { it.anchor }.filterNotNull().first()
            // The cache keeps only a few weeks, so the whole pager range is a small query.
            calendar.observeCached(anchor.minusDays(DAYS_EACH_SIDE.toLong()), anchor.plusDays(DAYS_EACH_SIDE.toLong()))
                .collect { cached -> _state.update { it.copy(cached = cached) } }
        }
    }

    /** The pager settled on [date]: reload it the first time it is shown; failed days are retried. */
    fun onDayShown(date: LocalDate) {
        shownDate = date
        val load = _state.value.loads[date]
        if (load == null || load.error != null && !load.inFlight) load(date, byUser = false)
    }

    /** Pull-to-refresh or "Повторити". Keeps the cached day on screen while loading. */
    fun refresh(date: LocalDate) = load(date, byUser = true)

    /** The screen is on screen (its composable started): reload the shown day and follow refresh signals. */
    fun onVisible() {
        shownDate?.let { load(it, byUser = false) }
        if (visibleJob?.isActive == true) return
        visibleJob = viewModelScope.launch {
            refreshes.signals.collect { signal ->
                val date = shownDate ?: return@collect
                if (signal.scope.affectsCalendar(date, date)) load(date, byUser = false)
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
        _state.update { it.copy(today = LocalDate.now(clock.withZone(zone))) }
    }

    private fun load(date: LocalDate, byUser: Boolean) {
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
        }
    }

    private fun TodayUiState.withLoad(date: LocalDate, load: DayLoad) = copy(loads = loads + (date to load))

    private fun ApiError.isWorthAMessage() =
        this !is ApiError.Network && this !is ApiError.Unauthorized && this !is ApiError.UpdateRequired
}
