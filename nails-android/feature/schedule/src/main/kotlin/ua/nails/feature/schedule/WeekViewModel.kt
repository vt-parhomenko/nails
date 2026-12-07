package ua.nails.feature.schedule

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.assisted.Assisted
import dagger.assisted.AssistedFactory
import dagger.assisted.AssistedInject
import dagger.hilt.android.lifecycle.HiltViewModel
import java.time.Clock
import java.time.DayOfWeek
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.temporal.TemporalAdjusters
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
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

/** One column of the week: compact appointment blocks of the shown masters. */
data class WeekDayColumn(
    val date: LocalDate,
    val appointments: List<CalendarAppointment>,
    /** No working time for any shown master that day. */
    val isDayOff: Boolean,
    /** False — this day of the week was never loaded (not in the cache). */
    val isLoaded: Boolean,
)

sealed interface WeekContent {
    data object Loading : WeekContent
    data class Loaded(val days: List<WeekDayColumn>) : WeekContent
    data class Failed(val error: UserError) : WeekContent
}

data class WeekPageState(
    val content: WeekContent = WeekContent.Loading,
    val isRefreshing: Boolean = false,
    /** The oldest load among the week's days (offline banner). */
    val updatedAt: Instant? = null,
)

data class WeekUiState(
    /** Monday of the pager's middle page; fixed for the life of the screen. */
    val anchor: LocalDate? = null,
    val today: LocalDate? = null,
    val zone: ZoneId? = null,
    val cached: Map<LocalDate, Cached<CalendarDay>> = emptyMap(),
    /** Loads by Monday of the week. */
    val loads: Map<LocalDate, DayLoad> = emptyMap(),
    val staffFilter: String? = null,
    val now: Instant = Instant.EPOCH,
) {
    fun week(monday: LocalDate): WeekPageState {
        val dates = (0L until DAYS_IN_WEEK).map { monday.plusDays(it) }
        val cachedDays = dates.mapNotNull { cached[it] }
        val load = loads[monday]
        val content = when {
            cachedDays.isNotEmpty() -> WeekContent.Loaded(
                dates.map { date ->
                    val day = cached[date]?.value
                    val staff = day?.staff?.filter { staffFilter == null || it.staffId == staffFilter }.orEmpty()
                    WeekDayColumn(
                        date = date,
                        appointments = staff.flatMap { it.appointments }.sortedWith(compareBy({ it.startsAt.toInstant() }, { it.id })),
                        isDayOff = day != null && staff.all { it.workIntervals.isEmpty() },
                        isLoaded = day != null,
                    )
                },
            )
            load?.error != null && !load.inFlight -> WeekContent.Failed(load.error)
            else -> WeekContent.Loading
        }
        return WeekPageState(
            content = content,
            isRefreshing = load?.inFlight == true && load.byUser && cachedDays.isNotEmpty(),
            updatedAt = cachedDays.minOfOrNull { it.fetchedAt },
        )
    }
}

sealed interface WeekEffect {
    data class ShowError(val error: UserError) : WeekEffect
}

/**
 * "Тиждень" (architecture 10.4, 10.7): seven columns from the same calendar cache as the day, so the last loaded
 * weeks are seen offline. The shown week is reloaded like the day in [TodayViewModel]: when shown first, when the
 * screen becomes visible, on pull-to-refresh and on refresh signals while visible.
 */
@HiltViewModel(assistedFactory = WeekViewModel.Factory::class)
class WeekViewModel @AssistedInject constructor(
    @Assisted private val initialDate: LocalDate?,
    private val sessions: SessionRepository,
    private val calendar: CalendarRepository,
    private val refreshes: RefreshCoordinator,
    private val clock: Clock,
) : ViewModel() {

    @AssistedFactory
    interface Factory {
        fun create(initialDate: LocalDate?): WeekViewModel
    }

    private val _state = MutableStateFlow(WeekUiState(now = clock.instant()))
    val state: StateFlow<WeekUiState> = _state.asStateFlow()

    private val _effects = Channel<WeekEffect>(Channel.BUFFERED)
    val effects: Flow<WeekEffect> = _effects.receiveAsFlow()

    private var shownMonday: LocalDate? = null
    private var visibleJob: Job? = null

    init {
        viewModelScope.launch {
            sessions.session.filterNotNull().collect { session ->
                val today = LocalDate.now(clock.withZone(session.timeZone))
                _state.update {
                    val filter = it.staffFilter?.takeIf { id -> session.tenantUi.staff.any { member -> member.id == id } }
                    it.copy(anchor = it.anchor ?: mondayOf(initialDate ?: today), today = today, zone = session.timeZone, staffFilter = filter)
                }
            }
        }
        viewModelScope.launch {
            val anchor = _state.map { it.anchor }.filterNotNull().first()
            calendar.observeCached(anchor.minusWeeks(WEEKS_EACH_SIDE.toLong()), anchor.plusWeeks(WEEKS_EACH_SIDE.toLong()).plusDays(6))
                .collect { cached -> _state.update { it.copy(cached = cached) } }
        }
    }

    fun onWeekShown(monday: LocalDate) {
        shownMonday = monday
        val load = _state.value.loads[monday]
        if (load == null || load.error != null && !load.inFlight) load(monday, byUser = false)
    }

    fun refresh(monday: LocalDate) = load(monday, byUser = true)

    fun selectStaff(staffId: String?) = _state.update { it.copy(staffFilter = staffId) }

    fun onVisible() {
        _state.update { it.copy(now = clock.instant()) }
        shownMonday?.let { load(it, byUser = false) }
        if (visibleJob?.isActive == true) return
        visibleJob = viewModelScope.launch {
            refreshes.signals.collect { signal ->
                val monday = shownMonday ?: return@collect
                if (signal.scope.affectsCalendar(monday, monday.plusDays(6))) load(monday, byUser = false)
            }
        }
    }

    fun onHidden() {
        visibleJob?.cancel()
        visibleJob = null
    }

    private fun load(monday: LocalDate, byUser: Boolean) {
        val current = _state.value.loads[monday]
        if (current?.inFlight == true) {
            if (byUser && !current.byUser) _state.update { it.withLoad(monday, current.copy(byUser = true)) }
            return
        }
        _state.update { it.withLoad(monday, DayLoad(inFlight = true, byUser = byUser)) }
        viewModelScope.launch {
            val error = (calendar.refresh(monday, monday.plusDays(6)) as? ApiResult.Failure)?.error
            _state.update { it.withLoad(monday, DayLoad(error = error?.toUserError())) }
            val anyCached = (0L until DAYS_IN_WEEK).any { monday.plusDays(it) in _state.value.cached }
            if (error != null && anyCached && error.isWorthAMessage()) _effects.send(WeekEffect.ShowError(error.toUserError()))
        }
    }

    private fun WeekUiState.withLoad(monday: LocalDate, load: DayLoad) = copy(loads = loads + (monday to load))

    private fun ApiError.isWorthAMessage() =
        this !is ApiError.Network && this !is ApiError.Unauthorized && this !is ApiError.UpdateRequired

    internal companion object {
        const val WEEKS_EACH_SIDE = 52
    }
}

internal const val DAYS_IN_WEEK = 7L

internal fun mondayOf(date: LocalDate): LocalDate = date.with(TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY))
