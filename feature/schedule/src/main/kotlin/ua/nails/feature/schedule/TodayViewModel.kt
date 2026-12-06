package ua.nails.feature.schedule

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import java.time.Clock
import java.time.LocalDate
import java.time.ZoneId
import javax.inject.Inject
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import ua.nails.core.data.AppointmentsRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.model.Appointment
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

sealed interface DayContent {
    data object Loading : DayContent
    data class Loaded(val appointments: List<Appointment>) : DayContent
    data class Failed(val error: DayError) : DayContent
}

/** Day errors; texts live in string resources (`today_error_*`). */
enum class DayError { Network, UpdateRequired, Server }

data class DayUiState(
    val content: DayContent = DayContent.Loading,
    val isRefreshing: Boolean = false,
)

data class TodayUiState(
    /** Date of the pager's middle page; fixed for the life of the screen. Null until the session is read. */
    val anchor: LocalDate? = null,
    val today: LocalDate? = null,
    val zone: ZoneId? = null,
    val days: Map<LocalDate, DayUiState> = emptyMap(),
) {
    fun day(date: LocalDate): DayUiState = days[date] ?: DayUiState()
}

@HiltViewModel
class TodayViewModel @Inject constructor(
    private val sessions: SessionRepository,
    private val appointments: AppointmentsRepository,
    private val clock: Clock,
) : ViewModel() {

    private val _state = MutableStateFlow(TodayUiState())
    val state: StateFlow<TodayUiState> = _state.asStateFlow()

    init {
        viewModelScope.launch {
            sessions.session.filterNotNull().collect { session ->
                val today = LocalDate.now(clock.withZone(session.timeZone))
                _state.update { it.copy(anchor = it.anchor ?: today, today = today, zone = session.timeZone) }
            }
        }
    }

    /** The pager settled on [date]: load it once; failed days are retried. */
    fun onDayShown(date: LocalDate) {
        val day = _state.value.days[date]
        if (day == null || day.content is DayContent.Failed && !day.isRefreshing) load(date, refreshing = false)
    }

    /** Pull-to-refresh or "retry". Keeps the old list on screen while loading. */
    fun refresh(date: LocalDate) {
        if (_state.value.day(date).isRefreshing) return
        load(date, refreshing = true)
    }

    /** Re-computes "today" (the app may stay open past midnight). */
    fun onResume() {
        val zone = _state.value.zone ?: return
        _state.update { it.copy(today = LocalDate.now(clock.withZone(zone))) }
    }

    fun logout() {
        viewModelScope.launch { sessions.logout() }
    }

    private fun load(date: LocalDate, refreshing: Boolean) {
        _state.update { state ->
            val old = state.day(date)
            val content = if (refreshing && old.content !is DayContent.Failed) old.content else DayContent.Loading
            state.withDay(date, DayUiState(content = content, isRefreshing = refreshing))
        }
        viewModelScope.launch {
            val content = when (val result = appointments.appointmentsForDay(date)) {
                is ApiResult.Success -> DayContent.Loaded(result.value)
                is ApiResult.Failure -> DayContent.Failed(result.error.toDayError())
            }
            _state.update { it.withDay(date, DayUiState(content = content, isRefreshing = false)) }
        }
    }

    private fun TodayUiState.withDay(date: LocalDate, day: DayUiState) = copy(days = days + (date to day))

    private fun ApiError.toDayError(): DayError = when (this) {
        is ApiError.Network -> DayError.Network
        is ApiError.UpdateRequired -> DayError.UpdateRequired
        // 401 also lands here for a moment: the session is cleared and the app returns to sign-in.
        else -> DayError.Server
    }
}
