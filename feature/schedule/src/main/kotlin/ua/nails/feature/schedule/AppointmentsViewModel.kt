package ua.nails.feature.schedule

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.assisted.Assisted
import dagger.assisted.AssistedFactory
import dagger.assisted.AssistedInject
import dagger.hilt.android.lifecycle.HiltViewModel
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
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
import ua.nails.core.data.AppointmentsRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.network.ApiResult
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

/** Statuses of each filter of "Записи" (architecture 10.4). */
internal val AppointmentsFilter.statuses: Set<AppointmentStatus>
    get() = when (this) {
        AppointmentsFilter.Pending -> setOf(AppointmentStatus.Pending)
        AppointmentsFilter.Upcoming -> setOf(AppointmentStatus.Pending, AppointmentStatus.Confirmed)
        AppointmentsFilter.Past -> setOf(AppointmentStatus.Completed, AppointmentStatus.NoShow, AppointmentStatus.Confirmed, AppointmentStatus.Pending)
        AppointmentsFilter.Cancelled -> setOf(AppointmentStatus.Cancelled, AppointmentStatus.Declined)
    }

/** Newest first for the past and cancelled ones, soonest first otherwise. */
internal val AppointmentsFilter.isNewestFirst: Boolean
    get() = this == AppointmentsFilter.Past || this == AppointmentsFilter.Cancelled

/**
 * The [index]-th period of dates a filter loads: GET /appointments takes at most 366 days and orders by start, so
 * "Записи" go in 30-day steps — forward for upcoming, back in time for past and cancelled ("Показати ще").
 * Pending ones fit in one request: a month back (still unanswered) and the rest of the year ahead, as the banner.
 * Null — nothing more to load (a year in each direction).
 */
fun appointmentsWindow(filter: AppointmentsFilter, today: LocalDate, index: Int): ClosedRange<LocalDate>? {
    if (index < 0 || index >= MAX_WINDOWS) return null
    val step = WINDOW_DAYS.toLong()
    val i = index.toLong()
    return when (filter) {
        AppointmentsFilter.Pending -> if (index == 0) {
            today.minusDays(TodayViewModel.PENDING_BEHIND_DAYS)..today.plusDays(TodayViewModel.PENDING_AHEAD_DAYS)
        } else {
            null
        }
        AppointmentsFilter.Upcoming -> today.plusDays(step * i)..today.plusDays(step * i + step - 1)
        AppointmentsFilter.Past -> today.minusDays(step * i + step - 1)..today.minusDays(step * i)
        // Cancellations of the coming month matter too: the first period reaches 30 days ahead.
        AppointmentsFilter.Cancelled -> if (index == 0) {
            today.minusDays(step)..today.plusDays(step)
        } else {
            today.minusDays(step * i + step)..today.minusDays(step * i + 1)
        }
    }
}

private const val WINDOW_DAYS = 30
private const val MAX_WINDOWS = 12

data class AppointmentsUiState(
    val filter: AppointmentsFilter,
    val staffFilter: String? = null,
    val query: String = "",
    val zone: ZoneId? = null,
    val today: LocalDate? = null,
    val now: Instant = Instant.EPOCH,
    val loaded: List<Appointment> = emptyList(),
    /** How many periods of [appointmentsWindow] are loaded. */
    val windows: Int = 0,
    val isLoading: Boolean = false,
    val error: UserError? = null,
) {
    val canLoadMore: Boolean get() = today != null && appointmentsWindow(filter, today, windows) != null

    /** What the filter and the search show, in the filter's order. */
    val visible: List<Appointment>
        get() {
            val byTime = loaded.filter { appointment ->
                when (filter) {
                    AppointmentsFilter.Upcoming -> appointment.endsAt.toInstant().isAfter(now)
                    AppointmentsFilter.Past -> !appointment.startsAt.toInstant().isAfter(now)
                    else -> true
                }
            }
            val found = byTime.filter { it.matches(query) }
            return if (filter.isNewestFirst) found.sortedByDescending { it.startsAt.toInstant() } else found.sortedBy { it.startsAt.toInstant() }
        }
}

/** Search among the loaded appointments: client name, phone digits, service names (the server has no search here). */
internal fun Appointment.matches(query: String): Boolean {
    val words = query.trim().lowercase().split(' ').filter { it.isNotBlank() }
    if (words.isEmpty()) return true
    val text = (listOfNotNull(clientName) + services).joinToString(" ").lowercase()
    val phoneDigits = clientPhone.orEmpty().filter { it.isDigit() }
    return words.all { word ->
        val digits = word.filter { it.isDigit() }
        word in text || digits.length >= MIN_PHONE_DIGITS && digits.length == word.length && digits in phoneDigits
    }
}

private const val MIN_PHONE_DIGITS = 3

sealed interface AppointmentsEffect {
    data class ShowError(val error: UserError) : AppointmentsEffect
}

/** "Записи" (architecture 10.4): filters, search, the studio owner's master filter; online only. */
@HiltViewModel(assistedFactory = AppointmentsViewModel.Factory::class)
class AppointmentsViewModel @AssistedInject constructor(
    @Assisted initialFilter: AppointmentsFilter,
    private val sessions: SessionRepository,
    private val appointments: AppointmentsRepository,
    private val refreshes: RefreshCoordinator,
    private val clock: Clock,
) : ViewModel() {

    @AssistedFactory
    interface Factory {
        fun create(filter: AppointmentsFilter): AppointmentsViewModel
    }

    private val _state = MutableStateFlow(AppointmentsUiState(filter = initialFilter, now = clock.instant()))
    val state: StateFlow<AppointmentsUiState> = _state.asStateFlow()

    private val _effects = Channel<AppointmentsEffect>(Channel.BUFFERED)
    val effects: Flow<AppointmentsEffect> = _effects.receiveAsFlow()

    private var loadJob: Job? = null
    private var visibleJob: Job? = null

    init {
        viewModelScope.launch {
            val session = sessions.session.filterNotNull().first()
            _state.update { it.copy(zone = session.timeZone, today = LocalDate.now(clock.withZone(session.timeZone))) }
        }
    }

    fun onVisible() {
        reload()
        if (visibleJob?.isActive == true) return
        visibleJob = viewModelScope.launch { refreshes.signals.collect { reload() } }
    }

    fun onHidden() {
        visibleJob?.cancel()
        visibleJob = null
    }

    fun selectFilter(filter: AppointmentsFilter) {
        if (filter == _state.value.filter) return
        _state.update { it.copy(filter = filter, loaded = emptyList(), windows = 0, error = null) }
        reload()
    }

    fun selectStaff(staffId: String?) {
        if (staffId == _state.value.staffFilter) return
        _state.update { it.copy(staffFilter = staffId, loaded = emptyList(), windows = 0, error = null) }
        reload()
    }

    fun onQueryChange(query: String) = _state.update { it.copy(query = query) }

    /** Re-reads every loaded period (at least the first one). */
    fun reload() = load(periods = maxOf(1, _state.value.windows), replace = true)

    /** The next period ("Показати ще"). */
    fun loadMore() = load(periods = 1, replace = false)

    private fun load(periods: Int, replace: Boolean) {
        if (loadJob?.isActive == true) {
            if (!replace) return
            loadJob?.cancel()
        }
        loadJob = viewModelScope.launch {
            val today = _state.map { it.today }.filterNotNull().first()
            val start = if (replace) 0 else _state.value.windows
            val snapshot = _state.value
            _state.update { it.copy(isLoading = true, now = clock.instant()) }
            val collected = mutableListOf<Appointment>()
            var loadedWindows = start
            for (index in start until start + periods) {
                val window = appointmentsWindow(snapshot.filter, today, index) ?: break
                when (val result = appointments.appointments(window.start, window.endInclusive, snapshot.filter.statuses, snapshot.staffFilter)) {
                    is ApiResult.Success -> {
                        collected += result.value
                        loadedWindows = index + 1
                    }
                    is ApiResult.Failure -> {
                        val error = result.error.toUserError()
                        _state.update { it.copy(isLoading = false, error = error) }
                        if (_state.value.loaded.isNotEmpty()) _effects.send(AppointmentsEffect.ShowError(error))
                        return@launch
                    }
                }
            }
            _state.update {
                val merged = if (replace) collected else it.loaded + collected
                it.copy(isLoading = false, error = null, loaded = merged.distinctBy { appointment -> appointment.id }, windows = loadedWindows)
            }
        }
    }
}
