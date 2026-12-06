package ua.nails.feature.rules

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import java.time.Clock
import java.time.LocalDate
import javax.inject.Inject
import kotlinx.coroutines.Job
import kotlinx.coroutines.async
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import ua.nails.core.data.ScheduleRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.model.ScheduleException
import ua.nails.core.model.StaffMember
import ua.nails.core.model.WeeklyTemplate
import ua.nails.core.network.ApiResult
import ua.nails.core.network.MasterNetworkDataSource
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

data class WorkScheduleUiState(
    val today: LocalDate? = null,
    /** Masters the studio owner picks from (architecture 10.4, «Графік вибраного майстра»); empty for everyone else. */
    val staff: List<StaffMember> = emptyList(),
    /** Whose schedule is shown: the picked master, or the user themselves. */
    val staffId: String? = null,
    val templates: List<WeeklyTemplate> = emptyList(),
    /** Exceptions from today on, by date. */
    val exceptions: List<ScheduleException> = emptyList(),
    val isLoading: Boolean = false,
    /** What is shown belongs to [staffId]. */
    val loaded: Boolean = false,
    val loadError: UserError? = null,
) {
    /** The version in force today. */
    val current: WeeklyTemplate? get() = today?.let { day -> templates.firstOrNull { it.isInForceOn(day) } }

    /** Versions that start later. */
    val later: List<WeeklyTemplate> get() = today?.let { day -> templates.filter { it.validFrom.isAfter(day) } }.orEmpty()
}

sealed interface WorkScheduleEffect {
    data class ShowError(val error: UserError) : WorkScheduleEffect
}

/**
 * «Графік роботи» (architecture 10.4, 7.17): the weekly template in force and later versions, exceptions from today on.
 * A master edits their own schedule; the studio owner picks any master. Online only.
 */
@HiltViewModel
class WorkScheduleViewModel @Inject constructor(
    sessions: SessionRepository,
    private val schedule: ScheduleRepository,
    private val refreshes: RefreshCoordinator,
    private val clock: Clock,
) : ViewModel() {

    private val _state = MutableStateFlow(WorkScheduleUiState())
    val state: StateFlow<WorkScheduleUiState> = _state.asStateFlow()

    private val _effects = Channel<WorkScheduleEffect>(Channel.BUFFERED)
    val effects: Flow<WorkScheduleEffect> = _effects.receiveAsFlow()

    private var loadJob: Job? = null
    private var visibleJob: Job? = null
    private var visible = false

    init {
        viewModelScope.launch {
            sessions.session.filterNotNull().collect { session ->
                val ui = session.tenantUi
                val staff = if (ui.showsStudioControls) ui.staff else emptyList()
                val before = _state.value.staffId
                val choices = staff.map { it.id }
                // Anyone but the studio owner sees their own schedule; the owner starts with their own if they work.
                val default = if (choices.isEmpty()) ui.ownStaffId else ui.ownStaffId?.takeIf { it in choices } ?: choices.firstOrNull()
                _state.update { state ->
                    val keep = state.staffId?.takeIf { if (choices.isEmpty()) it == ui.ownStaffId else it in choices }
                    state.copy(today = LocalDate.now(clock.withZone(session.timeZone)), staff = staff, staffId = keep ?: default)
                }
                if (visible && _state.value.staffId != before) reload()
            }
        }
    }

    /** On screen (also back from an editor): re-read and follow refresh signals while visible. */
    fun onVisible() {
        visible = true
        reload()
        if (visibleJob?.isActive == true) return
        visibleJob = viewModelScope.launch {
            refreshes.signals.collect { signal -> if (signal.scope.affectsCalendar(LocalDate.MIN, LocalDate.MAX)) reload() }
        }
    }

    fun onHidden() {
        visible = false
        visibleJob?.cancel()
        visibleJob = null
    }

    fun selectStaff(staffId: String) {
        if (staffId == _state.value.staffId) return
        _state.update { it.copy(staffId = staffId, loaded = false, templates = emptyList(), exceptions = emptyList(), loadError = null) }
        reload()
    }

    fun reload() {
        val staffId = _state.value.staffId
        val today = _state.value.today
        if (staffId == null || today == null) {
            if (today != null) _state.update { it.copy(loadError = UserError.NotFound) }
            return
        }
        loadJob?.cancel()
        _state.update { it.copy(isLoading = true) }
        loadJob = viewModelScope.launch {
            val templates = async { schedule.templates(staffId) }
            val exceptions = async {
                schedule.exceptions(staffId, today, today.plusDays(MasterNetworkDataSource.MAX_SCHEDULE_DAYS - 1L))
            }
            val t = templates.await()
            val e = exceptions.await()
            val failure = (t as? ApiResult.Failure ?: e as? ApiResult.Failure)?.error?.toUserError()
            if (failure != null) {
                val hadData = _state.value.loaded
                _state.update { it.copy(isLoading = false, loadError = if (hadData) null else failure) }
                if (hadData) _effects.send(WorkScheduleEffect.ShowError(failure))
                return@launch
            }
            _state.update {
                it.copy(
                    templates = (t as ApiResult.Success).value,
                    exceptions = (e as ApiResult.Success).value.sortedWith(compareBy({ x -> x.dateFrom }, { x -> x.createdAt })),
                    isLoading = false,
                    loaded = true,
                    loadError = null,
                )
            }
        }
    }
}
