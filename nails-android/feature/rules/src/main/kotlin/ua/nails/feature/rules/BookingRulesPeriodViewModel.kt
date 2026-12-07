package ua.nails.feature.rules

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.assisted.Assisted
import dagger.assisted.AssistedFactory
import dagger.assisted.AssistedInject
import dagger.hilt.android.lifecycle.HiltViewModel
import java.time.Clock
import java.time.LocalDate
import kotlinx.coroutines.async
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
import ua.nails.core.data.BookingRulesRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.model.BookingRules
import ua.nails.core.model.BookingRulesPeriod
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

data class BookingRulesPeriodUiState(
    val isNew: Boolean,
    val today: LocalDate? = null,
    val isStudio: Boolean = false,
    val isLoading: Boolean = true,
    val loadError: UserError? = null,
    /** The general rules, shown next to each rule the period may change. */
    val general: BookingRules? = null,
    /** The period as loaded (its `version` goes to `If-Match`); null for a new one. */
    val base: BookingRulesPeriod? = null,
    val dateFrom: LocalDate? = null,
    /** Null — open-ended. */
    val dateTo: LocalDate? = null,
    val form: OverridesForm = OverridesForm(),
    val serverErrors: Map<RuleField, String> = emptyMap(),
    val isSaving: Boolean = false,
    val isDeleting: Boolean = false,
) {
    private val isChanged: Boolean
        get() {
            val base = base ?: return true
            return dateFrom != base.dateFrom || dateTo != base.dateTo || form.toOverrides() != base.rules
        }

    val hasRule: Boolean get() = form.toOverrides()?.isEmpty == false

    val canSave: Boolean
        get() {
            val from = dateFrom ?: return false
            return !isLoading && loadError == null && !isSaving && !isDeleting && form.toOverrides() != null && hasRule &&
                (dateTo == null || !dateTo.isBefore(from)) && isChanged
        }
}

sealed interface BookingRulesPeriodEffect {
    data object Done : BookingRulesPeriodEffect

    data class ShowError(val error: UserError) : BookingRulesPeriodEffect

    data class ShowText(val text: String) : BookingRulesPeriodEffect
}

/**
 * A period with other booking rules (architecture 10.4, 7.18): dates (or no end) and the rules that differ; the rest
 * stays «як у загальних правилах». Owner only. Overlapping periods are refused by the server (422 `errors.date_from`).
 */
@HiltViewModel(assistedFactory = BookingRulesPeriodViewModel.Factory::class)
class BookingRulesPeriodViewModel @AssistedInject constructor(
    @Assisted private val key: BookingRulesPeriodKey,
    private val sessions: SessionRepository,
    private val repository: BookingRulesRepository,
    private val clock: Clock,
) : ViewModel() {

    @AssistedFactory
    interface Factory {
        fun create(key: BookingRulesPeriodKey): BookingRulesPeriodViewModel
    }

    private val _state = MutableStateFlow(BookingRulesPeriodUiState(isNew = key.periodId == null))
    val state: StateFlow<BookingRulesPeriodUiState> = _state.asStateFlow()

    private val _effects = Channel<BookingRulesPeriodEffect>(Channel.BUFFERED)
    val effects: Flow<BookingRulesPeriodEffect> = _effects.receiveAsFlow()

    init {
        load()
    }

    fun load() {
        _state.update { it.copy(isLoading = true, loadError = null) }
        viewModelScope.launch {
            val session = sessions.session.filterNotNull().first()
            val today = LocalDate.now(clock.withZone(session.timeZone))
            val rules = async { repository.rules() }
            val periods = async { repository.periods() }
            val r = rules.await()
            val p = periods.await()
            val failure = (r as? ApiResult.Failure ?: p as? ApiResult.Failure)?.error?.toUserError()
            val found = (p as? ApiResult.Success)?.value?.firstOrNull { it.id == key.periodId }
            _state.update { state ->
                val base = state.copy(today = today, isStudio = session.tenantUi.showsStudioControls, isLoading = false)
                when {
                    failure != null -> base.copy(loadError = failure)
                    key.periodId != null && found == null -> base.copy(loadError = UserError.NotFound)
                    else -> base.copy(
                        general = (r as ApiResult.Success).value,
                        base = found,
                        dateFrom = found?.dateFrom ?: state.dateFrom ?: today,
                        dateTo = found?.dateTo ?: if (found == null) state.dateTo ?: today.plusDays(DEFAULT_LENGTH_DAYS) else null,
                        form = found?.let { OverridesForm.of(it.rules) } ?: state.form,
                    )
                }
            }
        }
    }

    fun setDateFrom(date: LocalDate) = _state.update {
        val to = it.dateTo?.let { end -> if (end.isBefore(date)) date else end }
        it.copy(dateFrom = date, dateTo = to, serverErrors = it.serverErrors - RuleField.DateFrom - RuleField.DateTo)
    }

    /** Null — open-ended. */
    fun setDateTo(date: LocalDate?) = _state.update { it.copy(dateTo = date, serverErrors = it.serverErrors - RuleField.DateTo) }

    fun edit(change: (OverridesForm) -> OverridesForm) =
        _state.update { it.copy(form = change(it.form), serverErrors = it.serverErrors - RuleField.Rules) }

    fun save() {
        val state = _state.value
        val from = state.dateFrom ?: return
        val rules = state.form.toOverrides() ?: return
        if (!state.canSave) return
        _state.update { it.copy(isSaving = true, serverErrors = emptyMap()) }
        viewModelScope.launch {
            val base = state.base
            val result = if (base == null) {
                repository.createPeriod(from, state.dateTo, rules)
            } else {
                repository.updatePeriod(base.id, base.version, from, state.dateTo, rules)
            }
            _state.update { it.copy(isSaving = false) }
            when (result) {
                is ApiResult.Success -> _effects.send(BookingRulesPeriodEffect.Done)
                is ApiResult.Failure -> onFailure(result.error)
            }
        }
    }

    fun delete() {
        val state = _state.value
        val base = state.base ?: return
        if (state.isSaving || state.isDeleting) return
        _state.update { it.copy(isDeleting = true) }
        viewModelScope.launch {
            val result = repository.deletePeriod(base.id)
            _state.update { it.copy(isDeleting = false) }
            when (result) {
                is ApiResult.Success -> _effects.send(BookingRulesPeriodEffect.Done)
                // Already gone: the rules are what the master wanted.
                is ApiResult.Failure -> if ((result.error as? ApiError.Http)?.status == HTTP_NOT_FOUND) {
                    _effects.send(BookingRulesPeriodEffect.Done)
                } else {
                    _effects.send(BookingRulesPeriodEffect.ShowError(result.error.toUserError()))
                }
            }
        }
    }

    private suspend fun onFailure(error: ApiError) {
        val fields = error.problem?.fieldErrors.orEmpty()
        when {
            error.problemCode == ProblemCode.VERSION_MISMATCH -> {
                val fresh = (repository.periods() as? ApiResult.Success)?.value?.firstOrNull { it.id == key.periodId }
                if (fresh != null) _state.update { it.copy(base = fresh) }
                _effects.send(BookingRulesPeriodEffect.ShowError(UserError.Stale))
            }
            error.problemCode == ProblemCode.VALIDATION_FAILED && fields.isNotEmpty() -> {
                val (known, other) = ruleErrors(fields)
                _state.update { it.copy(serverErrors = known) }
                other.firstOrNull()?.let { _effects.send(BookingRulesPeriodEffect.ShowText(it)) }
            }
            else -> _effects.send(BookingRulesPeriodEffect.ShowError(error.toUserError()))
        }
    }

    private companion object {
        /** A new period starts as two weeks from today. */
        const val DEFAULT_LENGTH_DAYS = 13L
        const val HTTP_NOT_FOUND = 404
    }
}
