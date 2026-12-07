package ua.nails.feature.schedule

import androidx.annotation.StringRes
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.assisted.Assisted
import dagger.assisted.AssistedFactory
import dagger.assisted.AssistedInject
import dagger.hilt.android.lifecycle.HiltViewModel
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import ua.nails.core.data.AppointmentsRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.calendar.CalendarRepository
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

/** What the master can do with the appointment now (architecture 4.6, 7.19). */
enum class DetailsAction { Confirm, Decline, Complete, NoShow, Reschedule, Cancel, EditFinalPrice }

/**
 * Actions allowed by the status transitions of the server: "виконано" and "не прийшов" only after the start;
 * nothing for cancelled, declined and no-show; only the paid amount for a completed appointment.
 */
fun availableActions(status: AppointmentStatus, startsAt: OffsetDateTime, now: Instant): List<DetailsAction> = when (status) {
    AppointmentStatus.Pending -> listOf(DetailsAction.Confirm, DetailsAction.Decline, DetailsAction.Reschedule, DetailsAction.Cancel)
    AppointmentStatus.Confirmed -> if (!startsAt.toInstant().isAfter(now)) {
        listOf(DetailsAction.Complete, DetailsAction.NoShow, DetailsAction.Reschedule, DetailsAction.Cancel)
    } else {
        listOf(DetailsAction.Reschedule, DetailsAction.Cancel)
    }
    AppointmentStatus.Completed -> listOf(DetailsAction.EditFinalPrice)
    else -> emptyList()
}

/** Which change is being sent: its button shows progress, every other change waits. */
enum class DetailsBusy { Action, Note, FinalPrice }

data class AppointmentDetailsUiState(
    val zone: ZoneId? = null,
    val today: LocalDate? = null,
    val now: Instant = Instant.EPOCH,
    /** Online details; null until loaded. */
    val appointment: Appointment? = null,
    /** The block from the calendar cache: shown (read-only) while the details cannot be loaded, e.g. offline. */
    val cached: CalendarAppointment? = null,
    val isLoading: Boolean = true,
    val loadError: UserError? = null,
    val busy: DetailsBusy? = null,
) {
    val actions: List<DetailsAction>
        get() = appointment?.let { availableActions(it.status, it.startsAt, now) }
            ?: cached?.takeIf { loadError != UserError.NotFound }?.let { availableActions(it.status, it.startsAt, now) }
            ?: emptyList()
}

sealed interface DetailsEffect {
    data class ShowError(val error: UserError) : DetailsEffect

    data class ShowMessage(@param:StringRes val message: Int) : DetailsEffect

    /** A validation text of the server (422 `errors`), already in Ukrainian. */
    data class ShowText(val text: String) : DetailsEffect
}

/**
 * Appointment details (architecture 10.4): GET /appointments/{id} online, every action of its status, the master's
 * note and the paid amount. Each change sends the shown `version` (`If-Match`): if someone changed the appointment
 * meanwhile (412), or the action is no longer allowed (422 `invalid_status_transition`, 409 `conflict`), the screen
 * re-reads it and tells the master instead of acting on data they have not seen.
 */
@HiltViewModel(assistedFactory = AppointmentDetailsViewModel.Factory::class)
class AppointmentDetailsViewModel @AssistedInject constructor(
    @Assisted private val appointmentId: String,
    sessions: SessionRepository,
    calendar: CalendarRepository,
    private val appointments: AppointmentsRepository,
    private val refreshes: RefreshCoordinator,
    private val clock: Clock,
) : ViewModel() {

    @AssistedFactory
    interface Factory {
        fun create(appointmentId: String): AppointmentDetailsViewModel
    }

    private val _state = MutableStateFlow(AppointmentDetailsUiState(now = clock.instant()))
    val state: StateFlow<AppointmentDetailsUiState> = _state.asStateFlow()

    private val _effects = Channel<DetailsEffect>(Channel.BUFFERED)
    val effects: Flow<DetailsEffect> = _effects.receiveAsFlow()

    private var visibleJob: Job? = null
    private var loadJob: Job? = null

    init {
        viewModelScope.launch {
            sessions.session.filterNotNull().collect { session ->
                _state.update { it.copy(zone = session.timeZone, today = LocalDate.now(clock.withZone(session.timeZone))) }
            }
        }
        viewModelScope.launch {
            calendar.observeCachedAppointment(appointmentId).collect { cached -> _state.update { it.copy(cached = cached) } }
        }
    }

    /** On screen (also back from the reschedule form): re-read and follow refresh signals. */
    fun onVisible() {
        reload()
        if (visibleJob?.isActive == true) return
        visibleJob = viewModelScope.launch {
            refreshes.signals.collect { signal ->
                val date = _state.value.appointment?.startsAt?.toLocalDate() ?: _state.value.cached?.startsAt?.toLocalDate()
                if (date == null || signal.scope.affectsCalendar(date, date)) reload()
            }
        }
    }

    fun onHidden() {
        visibleJob?.cancel()
        visibleJob = null
    }

    fun reload() {
        if (loadJob?.isActive == true) return
        _state.update { it.copy(isLoading = true, now = clock.instant()) }
        loadJob = viewModelScope.launch {
            when (val result = appointments.appointment(appointmentId)) {
                is ApiResult.Success -> _state.update { it.copy(appointment = result.value, isLoading = false, loadError = null) }
                is ApiResult.Failure -> _state.update {
                    // 404: deleted or not visible any more — the cached block would only mislead.
                    val gone = result.error.toUserError() == UserError.NotFound
                    it.copy(
                        isLoading = false,
                        loadError = result.error.toUserError(),
                        appointment = if (gone) null else it.appointment,
                    )
                }
            }
        }
    }

    fun perform(action: AppointmentAction) = change(DetailsBusy.Action, successMessage(action)) { appointment ->
        appointments.act(appointment.id, action, appointment.version)
    }

    /** Null or blank removes the note. */
    fun saveNote(note: String?) = change(DetailsBusy.Note, R.string.details_note_saved) { appointment ->
        appointments.updateStaffNote(appointment.id, appointment.version ?: 0, note)
    }

    fun saveFinalPrice(amountMinor: Long) = change(DetailsBusy.FinalPrice, R.string.details_final_price_saved) { appointment ->
        appointments.updateFinalPrice(appointment.id, appointment.version ?: 0, amountMinor)
    }

    private fun change(busy: DetailsBusy, @StringRes success: Int, call: suspend (Appointment) -> ApiResult<Appointment>) {
        val appointment = _state.value.appointment ?: return
        if (_state.value.busy != null) return
        _state.update { it.copy(busy = busy) }
        viewModelScope.launch {
            val result = call(appointment)
            _state.update { it.copy(busy = null, now = clock.instant()) }
            when (result) {
                is ApiResult.Success -> {
                    _state.update { it.copy(appointment = result.value, loadError = null) }
                    _effects.send(DetailsEffect.ShowMessage(success))
                }
                is ApiResult.Failure -> onFailure(result.error)
            }
        }
    }

    private suspend fun onFailure(error: ApiError) {
        val fieldError = error.problem?.fieldErrors?.values?.flatten()?.firstOrNull()
        when {
            error.problemCode == ProblemCode.VERSION_MISMATCH -> {
                reload()
                _effects.send(DetailsEffect.ShowError(UserError.Stale))
            }
            error.problemCode == ProblemCode.INVALID_STATUS_TRANSITION || error.problemCode == ProblemCode.CONFLICT -> {
                reload()
                _effects.send(DetailsEffect.ShowMessage(R.string.details_changed_meanwhile))
            }
            error.problemCode == ProblemCode.VALIDATION_FAILED && fieldError != null -> _effects.send(DetailsEffect.ShowText(fieldError))
            else -> _effects.send(DetailsEffect.ShowError(error.toUserError()))
        }
    }

    @StringRes
    private fun successMessage(action: AppointmentAction): Int = when (action) {
        is AppointmentAction.Confirm -> R.string.details_confirmed
        is AppointmentAction.Decline -> R.string.details_declined
        is AppointmentAction.Cancel -> R.string.details_cancelled
        is AppointmentAction.Complete -> R.string.details_completed
        AppointmentAction.NoShow -> R.string.details_no_show
    }
}
