package ua.nails.feature.rules

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.assisted.Assisted
import dagger.assisted.AssistedFactory
import dagger.assisted.AssistedInject
import dagger.hilt.android.lifecycle.HiltViewModel
import java.time.Clock
import java.time.LocalDate
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import ua.nails.core.data.ScheduleRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.model.DayMinute
import ua.nails.core.model.ExceptionMode
import ua.nails.core.model.IntervalKind
import ua.nails.core.model.ScheduleException
import ua.nails.core.model.ScheduleExceptionDraft
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.MasterNetworkDataSource
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

/** Fields of the exception form the server may name in 422 `errors`. */
enum class ExceptionField { DateFrom, DateTo, Mode, Note }

data class ScheduleExceptionUiState(
    val isNew: Boolean,
    val today: LocalDate? = null,
    val isLoading: Boolean = true,
    val loadError: UserError? = null,
    /** The exception as loaded (its `version` goes to `If-Match`); null for a new one. */
    val base: ScheduleException? = null,
    val dateFrom: LocalDate? = null,
    val dateTo: LocalDate? = null,
    val mode: ExceptionMode = ExceptionMode.DayOff,
    val rows: List<IntervalRow> = emptyList(),
    val note: String = "",
    val fieldErrors: Map<ExceptionField, String> = emptyMap(),
    val rowErrors: Map<Int, String> = emptyMap(),
    /** Messages about the rows as a whole (`intervals`). */
    val intervalsErrors: List<String> = emptyList(),
    val isSaving: Boolean = false,
    val isDeleting: Boolean = false,
) {
    /** Rows the mode allows: none for a day off, only work for extra time, only breaks for a busy time. */
    val visibleRows: List<IntervalRow>
        get() = if (!mode.allowsIntervals) emptyList() else rows.filter { mode.onlyKind == null || it.kind == mode.onlyKind }.ordered()

    val draft: ScheduleExceptionDraft?
        get() {
            val from = dateFrom ?: return null
            val to = dateTo ?: return null
            return ScheduleExceptionDraft(from, to, mode, note.trim().ifEmpty { null }, visibleRows.toIntervals(null))
        }

    private val isChanged: Boolean
        get() {
            val base = base ?: return true
            val draft = draft ?: return false
            fun key(e: ScheduleExceptionDraft) = listOf(e.dateFrom, e.dateTo, e.mode, e.note, e.intervals.map { listOf(it.start, it.end, it.kind) }.toSet())
            return key(draft) != key(ScheduleExceptionDraft(base.dateFrom, base.dateTo, base.mode, base.note, base.intervals))
        }

    val canSave: Boolean
        get() {
            val draft = draft ?: return false
            // Extra time and a busy time need a row; a day off has none; «інші години» without rows is a day off.
            val rowsOk = visibleRows.all { it.isValid } && (mode.onlyKind == null || visibleRows.isNotEmpty())
            return !isLoading && loadError == null && !isSaving && !isDeleting && !draft.dateTo.isBefore(draft.dateFrom) && rowsOk &&
                note.length <= NOTE_MAX_LENGTH && isChanged
        }

    companion object {
        /** Server limit (architecture 7.17). */
        const val NOTE_MAX_LENGTH = 200
    }
}

sealed interface ScheduleExceptionEffect {
    /** Saved or deleted: back to the schedule. */
    data object Done : ScheduleExceptionEffect

    data class ShowError(val error: UserError) : ScheduleExceptionEffect

    data class ShowText(val text: String) : ScheduleExceptionEffect
}

/**
 * A schedule exception (architecture 10.4, 4.4, 7.17): a day off, other hours, extra working time or a busy time on a
 * date or a period, with a note for the master. An edit sends every field with the exception's `version`; a change
 * meanwhile (412) re-reads it.
 */
@HiltViewModel(assistedFactory = ScheduleExceptionViewModel.Factory::class)
class ScheduleExceptionViewModel @AssistedInject constructor(
    @Assisted private val key: ScheduleExceptionKey,
    private val sessions: SessionRepository,
    private val schedule: ScheduleRepository,
    private val clock: Clock,
) : ViewModel() {

    @AssistedFactory
    interface Factory {
        fun create(key: ScheduleExceptionKey): ScheduleExceptionViewModel
    }

    private val _state = MutableStateFlow(ScheduleExceptionUiState(isNew = key.exceptionId == null))
    val state: StateFlow<ScheduleExceptionUiState> = _state.asStateFlow()

    private val _effects = Channel<ScheduleExceptionEffect>(Channel.BUFFERED)
    val effects: Flow<ScheduleExceptionEffect> = _effects.receiveAsFlow()

    private var nextKey = 1
    private var sentKeys: List<Int> = emptyList()

    init {
        load()
    }

    fun load() {
        _state.update { it.copy(isLoading = true, loadError = null) }
        viewModelScope.launch {
            val session = sessions.session.filterNotNull().first()
            val today = LocalDate.now(clock.withZone(session.timeZone))
            val id = key.exceptionId
            if (id == null) {
                _state.update { it.copy(today = today, isLoading = false, dateFrom = it.dateFrom ?: today, dateTo = it.dateTo ?: today) }
                return@launch
            }
            when (val result = schedule.exceptions(key.staffId, today, today.plusDays(MasterNetworkDataSource.MAX_SCHEDULE_DAYS - 1L))) {
                is ApiResult.Failure -> _state.update { it.copy(today = today, isLoading = false, loadError = result.error.toUserError()) }
                is ApiResult.Success -> {
                    val found = result.value.firstOrNull { it.id == id }
                    _state.update {
                        if (found == null) it.copy(today = today, isLoading = false, loadError = UserError.NotFound) else it.withBase(found, today)
                    }
                }
            }
        }
    }

    fun setDateFrom(date: LocalDate) = _state.update {
        val to = it.dateTo?.takeIf { end -> !end.isBefore(date) } ?: date
        it.copy(dateFrom = date, dateTo = to, fieldErrors = it.fieldErrors - ExceptionField.DateFrom - ExceptionField.DateTo)
    }

    fun setDateTo(date: LocalDate) = _state.update { it.copy(dateTo = date, fieldErrors = it.fieldErrors - ExceptionField.DateTo) }

    /** Another mode keeps the rows it allows and gives a default row when it needs one. */
    fun setMode(mode: ExceptionMode) = _state.update { state ->
        val kept = state.rows.filter { mode.onlyKind == null || it.kind == mode.onlyKind }
        val rows = when {
            !mode.allowsIntervals || kept.isNotEmpty() -> state.rows
            mode == ExceptionMode.AddBreak -> state.rows + IntervalRow(nextKey++, DefaultHours.BREAK_START, DefaultHours.BREAK_END, IntervalKind.Break)
            else -> state.rows + IntervalRow(nextKey++, DefaultHours.WORK_START, DefaultHours.WORK_END)
        }
        state.copy(mode = mode, rows = rows, fieldErrors = state.fieldErrors - ExceptionField.Mode, intervalsErrors = emptyList())
    }

    fun addRow(kind: IntervalKind) = _state.update { state ->
        val row = if (kind == IntervalKind.Break) {
            IntervalRow(nextKey++, DefaultHours.BREAK_START, DefaultHours.BREAK_END, IntervalKind.Break)
        } else {
            IntervalRow(nextKey++, DefaultHours.WORK_START, DefaultHours.WORK_END)
        }
        state.copy(rows = state.rows + row, intervalsErrors = emptyList())
    }

    fun removeRow(rowKey: Int) = _state.update { it.copy(rows = it.rows.filterNot { row -> row.key == rowKey }, rowErrors = it.rowErrors - rowKey) }

    fun setStart(rowKey: Int, time: DayMinute) = editRow(rowKey) { it.copy(start = time) }

    fun setEnd(rowKey: Int, time: DayMinute) = editRow(rowKey) { it.copy(end = time) }

    fun setNote(note: String) = _state.update { it.copy(note = note, fieldErrors = it.fieldErrors - ExceptionField.Note) }

    fun save() {
        val state = _state.value
        val draft = state.draft
        if (!state.canSave || draft == null) return
        _state.update { it.copy(isSaving = true, fieldErrors = emptyMap(), rowErrors = emptyMap(), intervalsErrors = emptyList()) }
        sentKeys = state.visibleRows.map { it.key }
        viewModelScope.launch {
            val base = state.base
            val result = if (base == null) {
                schedule.createException(key.staffId, draft)
            } else {
                schedule.updateException(key.staffId, base, draft)
            }
            _state.update { it.copy(isSaving = false) }
            when (result) {
                is ApiResult.Success -> _effects.send(ScheduleExceptionEffect.Done)
                is ApiResult.Failure -> onFailure(result.error)
            }
        }
    }

    fun delete() {
        val state = _state.value
        val base = state.base ?: return
        if (state.isDeleting || state.isSaving) return
        _state.update { it.copy(isDeleting = true) }
        viewModelScope.launch {
            val result = schedule.deleteException(key.staffId, base)
            _state.update { it.copy(isDeleting = false) }
            when (result) {
                is ApiResult.Success -> _effects.send(ScheduleExceptionEffect.Done)
                // Already gone: the schedule is what the master wanted.
                is ApiResult.Failure -> if ((result.error as? ApiError.Http)?.status == HTTP_NOT_FOUND) {
                    _effects.send(ScheduleExceptionEffect.Done)
                } else {
                    _effects.send(ScheduleExceptionEffect.ShowError(result.error.toUserError()))
                }
            }
        }
    }

    private suspend fun onFailure(error: ApiError) {
        val fields = error.problem?.fieldErrors.orEmpty()
        when {
            error.problemCode == ProblemCode.VERSION_MISMATCH -> {
                // Changed meanwhile (another device, the agent): take the new version, keep what the master typed.
                val today = _state.value.today ?: return
                val fresh = (schedule.exceptions(key.staffId, today, today.plusDays(MasterNetworkDataSource.MAX_SCHEDULE_DAYS - 1L)) as? ApiResult.Success)
                    ?.value?.firstOrNull { it.id == key.exceptionId }
                if (fresh != null) _state.update { it.copy(base = fresh) }
                _effects.send(ScheduleExceptionEffect.ShowError(UserError.Stale))
            }
            error.problemCode == ProblemCode.VALIDATION_FAILED && fields.isNotEmpty() -> {
                val split = intervalErrors(fields, sentKeys)
                val byField = fields.mapNotNull { (name, messages) ->
                    val field = when (name) {
                        "date_from" -> ExceptionField.DateFrom
                        "date_to" -> ExceptionField.DateTo
                        "mode" -> ExceptionField.Mode
                        "note" -> ExceptionField.Note
                        else -> null
                    } ?: return@mapNotNull null
                    messages.firstOrNull()?.let { field to it }
                }.toMap()
                _state.update { it.copy(fieldErrors = byField, rowErrors = split.byRow, intervalsErrors = split.other) }
                if (byField.isEmpty() && split.byRow.isEmpty() && split.other.isEmpty()) {
                    fields.values.flatten().firstOrNull()?.let { _effects.send(ScheduleExceptionEffect.ShowText(it)) }
                }
            }
            else -> _effects.send(ScheduleExceptionEffect.ShowError(error.toUserError()))
        }
    }

    private fun editRow(rowKey: Int, change: (IntervalRow) -> IntervalRow) = _state.update { state ->
        state.copy(rows = state.rows.map { if (it.key == rowKey) change(it) else it }, rowErrors = state.rowErrors - rowKey)
    }

    private fun ScheduleExceptionUiState.withBase(exception: ScheduleException, today: LocalDate) = copy(
        today = today,
        isLoading = false,
        loadError = null,
        base = exception,
        dateFrom = exception.dateFrom,
        dateTo = exception.dateTo,
        mode = exception.mode,
        rows = exception.intervals.map { IntervalRow(nextKey++, it.start, it.end, it.kind) },
        note = exception.note.orEmpty(),
    )

    private companion object {
        const val HTTP_NOT_FOUND = 404
    }
}
