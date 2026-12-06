package ua.nails.feature.stats

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import java.time.Clock
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.temporal.TemporalAdjusters
import javax.inject.Inject
import kotlinx.coroutines.Job
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.StatsRepository
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.model.CreditUsage
import ua.nails.core.model.StatsSummary
import ua.nails.core.model.TenantUi
import ua.nails.core.network.ApiResult
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

enum class StatsPeriod { Week, Month, Year }

data class StatsUiState(
    val period: StatsPeriod = StatsPeriod.Month,
    /** The first day of the shown period; null until the session (and its time zone) is known. */
    val start: LocalDate? = null,
    val today: LocalDate? = null,
    val summary: StatsSummary? = null,
    val isLoading: Boolean = false,
    /** A failed load; the last loaded numbers (if any) stay on screen. */
    val error: UserError? = null,
    val tenantUi: TenantUi = TenantUi.Solo,
    /** Studio owner: one master or null for the whole studio. */
    val staffFilter: String? = null,
    val usage: CreditUsage? = null,
) {
    val end: LocalDate? get() = start?.let { periodEnd(period, it) }

    /** The current period: no «next» beyond it. */
    val isCurrent: Boolean get() = today != null && start == periodStart(period, today)

    /** The numbers on screen belong to the chosen period and master (not to the previous choice still loading). */
    val shown: StatsSummary? get() = summary?.takeIf { it.from == start && it.to == end && it.staffId == staffFilter }
}

/** Monday of the week, the 1st of the month, January 1st. */
internal fun periodStart(period: StatsPeriod, date: LocalDate): LocalDate = when (period) {
    StatsPeriod.Week -> date.with(TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY))
    StatsPeriod.Month -> date.withDayOfMonth(1)
    StatsPeriod.Year -> date.withDayOfYear(1)
}

/** Inclusive; a year is 365 or 366 days — within the server's limit. */
internal fun periodEnd(period: StatsPeriod, start: LocalDate): LocalDate = when (period) {
    StatsPeriod.Week -> start.plusDays(6)
    StatsPeriod.Month -> start.with(TemporalAdjusters.lastDayOfMonth())
    StatsPeriod.Year -> start.with(TemporalAdjusters.lastDayOfYear())
}

private fun StatsPeriod.shift(start: LocalDate, by: Long): LocalDate = when (this) {
    StatsPeriod.Week -> start.plusWeeks(by)
    StatsPeriod.Month -> start.plusMonths(by)
    StatsPeriod.Year -> start.plusYears(by)
}

/**
 * «Статистика» (architecture 10.4, 7.22, plan 1.4.5): a week, a month or a year (arrows move between them) — appointments
 * by status, cancellations by who cancelled, no-shows, revenue and average check of completed ones, top services,
 * sources (the channel and the link label: `qr`, `link`, `ig` apart), new and returning clients; the studio owner can
 * narrow it to one master. And the credits left for AI and SMS in percent (plan 1.5.1). Online only: the numbers are
 * re-read when the screen shows and on refresh signals of its dates; offline the last ones stay under the banner.
 */
@HiltViewModel
class StatsViewModel @Inject constructor(
    private val stats: StatsRepository,
    private val sessions: SessionRepository,
    private val refreshes: RefreshCoordinator,
    private val clock: Clock,
) : ViewModel() {

    private val _state = MutableStateFlow(StatsUiState())
    val state: StateFlow<StatsUiState> = _state.asStateFlow()

    private var visibleJob: Job? = null
    private var loadJob: Job? = null

    init {
        viewModelScope.launch {
            sessions.session.filterNotNull().collect { session ->
                val today = LocalDate.now(clock.withZone(session.timeZone))
                val firstTime = _state.value.start == null
                _state.update {
                    val filter = it.staffFilter?.takeIf { id -> session.tenantUi.staff.any { member -> member.id == id } }
                    it.copy(
                        today = today,
                        start = it.start ?: periodStart(it.period, today),
                        tenantUi = session.tenantUi,
                        staffFilter = if (session.tenantUi.showsStudioControls) filter else null,
                    )
                }
                if (firstTime) load()
            }
        }
    }

    fun onVisible() {
        // The first load may still be running (the session arrived a moment ago): no second request for the same.
        if (loadJob?.isActive != true) load()
        loadUsage()
        if (visibleJob?.isActive == true) return
        visibleJob = viewModelScope.launch {
            refreshes.signals.collect { signal ->
                val state = _state.value
                val start = state.start ?: return@collect
                val end = state.end ?: return@collect
                if (signal.scope.affectsCalendar(start, end)) load()
            }
        }
    }

    fun onHidden() {
        visibleJob?.cancel()
        visibleJob = null
    }

    fun selectPeriod(period: StatsPeriod) {
        val today = _state.value.today ?: return
        if (period == _state.value.period) return
        _state.update { it.copy(period = period, start = periodStart(period, today)) }
        load()
    }

    fun previous() = move(-1)

    fun next() {
        if (!_state.value.isCurrent) move(1)
    }

    private fun move(by: Long) {
        val start = _state.value.start ?: return
        _state.update { it.copy(start = it.period.shift(start, by)) }
        load()
    }

    /** Studio owner's chips; null — the whole studio. */
    fun selectStaff(staffId: String?) {
        if (staffId == _state.value.staffFilter) return
        _state.update { it.copy(staffFilter = staffId) }
        load()
    }

    fun retry() = load()

    private fun load() {
        val state = _state.value
        val start = state.start ?: return
        val end = state.end ?: return
        loadJob?.cancel()
        _state.update { it.copy(isLoading = true, error = null) }
        loadJob = viewModelScope.launch {
            when (val result = stats.summary(start, end, state.staffFilter)) {
                is ApiResult.Success -> _state.update { it.copy(isLoading = false, summary = result.value) }
                is ApiResult.Failure -> _state.update { it.copy(isLoading = false, error = result.error.toUserError()) }
            }
        }
    }

    private fun loadUsage() {
        viewModelScope.launch {
            // Missing (offline, a server before 1.5.1) — the card is simply not shown.
            (stats.usage() as? ApiResult.Success)?.let { usage -> _state.update { it.copy(usage = usage.value) } }
        }
    }
}
