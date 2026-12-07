package ua.nails.feature.rules

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.assisted.Assisted
import dagger.assisted.AssistedFactory
import dagger.assisted.AssistedInject
import dagger.hilt.android.lifecycle.HiltViewModel
import java.time.Clock
import java.time.DayOfWeek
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
import ua.nails.core.model.IntervalKind
import ua.nails.core.model.ScheduleInterval
import ua.nails.core.model.WeeklyTemplate
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

data class WeeklyTemplateUiState(
    val today: LocalDate? = null,
    val isLoading: Boolean = true,
    val loadError: UserError? = null,
    /** Every version from today on, as loaded. */
    val versions: List<WeeklyTemplate> = emptyList(),
    /** The version the edit started from (null — none yet). */
    val base: WeeklyTemplate? = null,
    val validFrom: LocalDate? = null,
    /** Rows of each day of the week; a day without work rows is a day off. */
    val days: Map<DayOfWeek, List<IntervalRow>> = emptyMap(),
    /** Server messages by row key (`intervals.N…`). */
    val rowErrors: Map<Int, String> = emptyMap(),
    /** Server messages about the template as a whole or `valid_from`. */
    val formErrors: List<String> = emptyList(),
    val isSaving: Boolean = false,
) {
    fun rows(day: DayOfWeek): List<IntervalRow> = days[day].orEmpty()

    fun isWorking(day: DayOfWeek): Boolean = rows(day).any { it.kind == IntervalKind.Work }

    /** Versions that start on or after [validFrom] besides the edited one: the server replaces them with this one. */
    val replacedLater: List<WeeklyTemplate>
        get() {
            val from = validFrom ?: return emptyList()
            return versions.filter { it.id != base?.id && !it.validFrom.isBefore(from) }
        }

    val intervals: List<ScheduleInterval>
        get() = DayOfWeek.entries.flatMap { day -> rows(day).ordered().toIntervals(day) }

    val hasInvalidRows: Boolean get() = days.values.flatten().any { !it.isValid }

    private val isChanged: Boolean
        get() {
            val base = base ?: return true
            fun key(list: List<ScheduleInterval>) = list.map { listOf(it.weekday, it.start.minutes, it.end.minutes, it.kind) }.toSet()
            return key(base.intervals) != key(intervals) || validFrom != defaultValidFrom(base, today)
        }

    val canSave: Boolean get() = !isLoading && loadError == null && !isSaving && validFrom != null && !hasInvalidRows && isChanged

    companion object {
        /** A later version keeps its date; the one in force changes from today. */
        fun defaultValidFrom(base: WeeklyTemplate?, today: LocalDate?): LocalDate? =
            if (base != null && today != null && base.validFrom.isAfter(today)) base.validFrom else today
    }
}

sealed interface WeeklyTemplateEffect {
    data object Saved : WeeklyTemplateEffect

    data class ShowError(val error: UserError) : WeeklyTemplateEffect
}

/**
 * The weekly template editor (architecture 10.4, 7.17): several working intervals and breaks per day, in force from a
 * date. Saving sends the template whole (`PUT`): the version in force closes the day before, later versions starting
 * on or after that date are replaced. Overlaps and breaks outside work are checked by the server; its messages land
 * on the rows.
 */
@HiltViewModel(assistedFactory = WeeklyTemplateViewModel.Factory::class)
class WeeklyTemplateViewModel @AssistedInject constructor(
    @Assisted private val key: WeeklyTemplateKey,
    private val sessions: SessionRepository,
    private val schedule: ScheduleRepository,
    private val clock: Clock,
) : ViewModel() {

    @AssistedFactory
    interface Factory {
        fun create(key: WeeklyTemplateKey): WeeklyTemplateViewModel
    }

    private val _state = MutableStateFlow(WeeklyTemplateUiState())
    val state: StateFlow<WeeklyTemplateUiState> = _state.asStateFlow()

    private val _effects = Channel<WeeklyTemplateEffect>(Channel.BUFFERED)
    val effects: Flow<WeeklyTemplateEffect> = _effects.receiveAsFlow()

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
            when (val result = schedule.templates(key.staffId)) {
                is ApiResult.Failure -> _state.update { it.copy(today = today, isLoading = false, loadError = result.error.toUserError()) }
                is ApiResult.Success -> {
                    val versions = result.value
                    val base = versions.firstOrNull { it.id == key.templateId }
                        ?: versions.firstOrNull { it.isInForceOn(today) }
                        ?: versions.firstOrNull()
                    _state.update {
                        it.copy(
                            today = today,
                            isLoading = false,
                            versions = versions,
                            base = base,
                            validFrom = WeeklyTemplateUiState.defaultValidFrom(base, today),
                            days = base?.toRows() ?: emptyMap(),
                            rowErrors = emptyMap(),
                            formErrors = emptyList(),
                        )
                    }
                }
            }
        }
    }

    fun setValidFrom(date: LocalDate) = _state.update { it.copy(validFrom = date, formErrors = emptyList()) }

    /** Turning a day on copies the nearest working day before it (or 09:00–18:00); off clears it. */
    fun setWorking(day: DayOfWeek, working: Boolean) = _state.update { state ->
        val rows = if (working) {
            val source = generateSequence(day.minus(1)) { it.minus(1) }.take(DAYS_IN_WEEK - 1).firstOrNull { state.isWorking(it) }
            source?.let { state.rows(it).map { row -> row.copy(key = nextKey++) } }
                ?: listOf(IntervalRow(nextKey++, DefaultHours.WORK_START, DefaultHours.WORK_END))
        } else {
            emptyList()
        }
        state.copy(days = state.days + (day to rows), rowErrors = state.rowErrors - state.rows(day).map { it.key }.toSet())
    }

    /** A new working interval after the last one, or a break in the middle of the day. */
    fun addRow(day: DayOfWeek, kind: IntervalKind) = _state.update { state ->
        val rows = state.rows(day)
        val row = if (kind == IntervalKind.Break) {
            IntervalRow(nextKey++, DefaultHours.BREAK_START, DefaultHours.BREAK_END, IntervalKind.Break)
        } else {
            val lastEnd = rows.filter { it.kind == IntervalKind.Work }.maxOfOrNull { it.end }
            val start = lastEnd?.let { minOf(DayMinute(it.minutes + DayMinute.MINUTES_IN_HOUR), DayMinute.of(23)) } ?: DefaultHours.WORK_START
            IntervalRow(nextKey++, start, minOf(DayMinute(start.minutes + DayMinute.MINUTES_IN_HOUR), DayMinute.END_OF_DAY))
        }
        state.copy(days = state.days + (day to rows + row))
    }

    fun removeRow(day: DayOfWeek, rowKey: Int) = _state.update { state ->
        state.copy(days = state.days + (day to state.rows(day).filterNot { it.key == rowKey }), rowErrors = state.rowErrors - rowKey)
    }

    fun setStart(day: DayOfWeek, rowKey: Int, time: DayMinute) = editRow(day, rowKey) { it.copy(start = time) }

    fun setEnd(day: DayOfWeek, rowKey: Int, time: DayMinute) = editRow(day, rowKey) { it.copy(end = time) }

    fun save() {
        val state = _state.value
        if (!state.canSave) return
        _state.update { it.copy(isSaving = true, rowErrors = emptyMap(), formErrors = emptyList()) }
        sentKeys = DayOfWeek.entries.flatMap { day -> state.rows(day).ordered().map { it.key } }
        viewModelScope.launch {
            val validFrom = state.validFrom?.takeIf { it != state.today }
            when (val result = schedule.setTemplate(key.staffId, validFrom, state.intervals)) {
                is ApiResult.Success -> {
                    _state.update { it.copy(isSaving = false) }
                    _effects.send(WeeklyTemplateEffect.Saved)
                }
                is ApiResult.Failure -> {
                    _state.update { it.copy(isSaving = false) }
                    val fields = result.error.problem?.fieldErrors.orEmpty()
                    if (result.error.problemCode == ProblemCode.VALIDATION_FAILED && fields.isNotEmpty()) {
                        val split = intervalErrors(fields, sentKeys)
                        val rest = fields.filterKeys { it != "intervals" && !it.startsWith("intervals.") }.values.mapNotNull { it.firstOrNull() }
                        _state.update { it.copy(rowErrors = split.byRow, formErrors = split.other + rest) }
                    } else {
                        _effects.send(WeeklyTemplateEffect.ShowError(result.error.toUserError()))
                    }
                }
            }
        }
    }

    private fun editRow(day: DayOfWeek, rowKey: Int, change: (IntervalRow) -> IntervalRow) = _state.update { state ->
        state.copy(
            days = state.days + (day to state.rows(day).map { if (it.key == rowKey) change(it) else it }),
            rowErrors = state.rowErrors - rowKey,
        )
    }

    private fun WeeklyTemplate.toRows(): Map<DayOfWeek, List<IntervalRow>> = DayOfWeek.entries.associateWith { day ->
        intervalsOf(day).map { IntervalRow(nextKey++, it.start, it.end, it.kind) }
    }

    private companion object {
        const val DAYS_IN_WEEK = 7
    }
}
