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
import ua.nails.core.data.BookingRulesRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.model.BookingRules
import ua.nails.core.model.BookingRulesPeriod
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

data class BookingRulesUiState(
    val today: LocalDate? = null,
    /** Rules are shared by the studio: only the owner changes them (architecture 7.18). */
    val isOwner: Boolean = false,
    /** «Будь-який вільний майстер» is a studio rule. */
    val isStudio: Boolean = false,
    val isLoading: Boolean = true,
    val loadError: UserError? = null,
    val base: BookingRules? = null,
    val form: RulesForm? = null,
    val periods: List<BookingRulesPeriod> = emptyList(),
    /** Server messages (422 `errors`) by field. */
    val serverErrors: Map<RuleField, String> = emptyMap(),
    val isSaving: Boolean = false,
) {
    val isChanged: Boolean get() = base != null && form != null && form != RulesForm.of(base)

    val canSave: Boolean
        get() = isOwner && !isSaving && isChanged && base != null && form?.toRules(base.version) != null
}

sealed interface BookingRulesEffect {
    data object Saved : BookingRulesEffect

    data class ShowError(val error: UserError) : BookingRulesEffect

    data class ShowText(val text: String) : BookingRulesEffect
}

/**
 * «Правила запису» (architecture 10.4, 7.18): the general rules as one form (sent whole with `PUT`) and the periods
 * with other rules. Every change bumps `calendar_version`, so the booking page shows new windows at once (6.8).
 */
@HiltViewModel
class BookingRulesViewModel @Inject constructor(
    sessions: SessionRepository,
    private val repository: BookingRulesRepository,
    private val clock: Clock,
) : ViewModel() {

    private val _state = MutableStateFlow(BookingRulesUiState())
    val state: StateFlow<BookingRulesUiState> = _state.asStateFlow()

    private val _effects = Channel<BookingRulesEffect>(Channel.BUFFERED)
    val effects: Flow<BookingRulesEffect> = _effects.receiveAsFlow()

    private var loadJob: Job? = null

    init {
        viewModelScope.launch {
            sessions.session.filterNotNull().collect { session ->
                _state.update {
                    it.copy(
                        today = LocalDate.now(clock.withZone(session.timeZone)),
                        isOwner = session.tenantUi.isOwner,
                        isStudio = session.tenantUi.showsStudioControls,
                    )
                }
            }
        }
    }

    /** On screen (also back from a period): periods again; the rules only while the master has not changed them. */
    fun onVisible() = reload()

    fun reload() {
        loadJob?.cancel()
        _state.update { it.copy(isLoading = true) }
        loadJob = viewModelScope.launch {
            val rules = async { repository.rules() }
            val periods = async { repository.periods() }
            val r = rules.await()
            val p = periods.await()
            val failure = (r as? ApiResult.Failure ?: p as? ApiResult.Failure)?.error?.toUserError()
            if (failure != null) {
                val shown = _state.value.base != null
                _state.update { it.copy(isLoading = false, loadError = if (shown) null else failure) }
                if (shown) _effects.send(BookingRulesEffect.ShowError(failure))
                return@launch
            }
            val fresh = (r as ApiResult.Success).value
            _state.update {
                val keepForm = it.isChanged
                it.copy(
                    isLoading = false,
                    loadError = null,
                    base = fresh,
                    form = if (keepForm) it.form else RulesForm.of(fresh),
                    periods = (p as ApiResult.Success).value,
                )
            }
        }
    }

    fun edit(change: (RulesForm) -> RulesForm) = _state.update { state ->
        val form = state.form ?: return@update state
        state.copy(form = change(form), serverErrors = emptyMap())
    }

    fun save() {
        val state = _state.value
        val base = state.base ?: return
        val rules = state.form?.toRules(base.version) ?: return
        if (!state.canSave) return
        _state.update { it.copy(isSaving = true, serverErrors = emptyMap()) }
        viewModelScope.launch {
            when (val result = repository.update(rules)) {
                is ApiResult.Success -> {
                    _state.update { it.copy(isSaving = false, base = result.value, form = RulesForm.of(result.value)) }
                    _effects.send(BookingRulesEffect.Saved)
                }
                is ApiResult.Failure -> {
                    _state.update { it.copy(isSaving = false) }
                    val fields = result.error.problem?.fieldErrors.orEmpty()
                    if (result.error.problemCode == ProblemCode.VALIDATION_FAILED && fields.isNotEmpty()) {
                        val (known, other) = ruleErrors(fields)
                        _state.update { it.copy(serverErrors = known) }
                        other.firstOrNull()?.let { _effects.send(BookingRulesEffect.ShowText(it)) }
                    } else {
                        _effects.send(BookingRulesEffect.ShowError(result.error.toUserError()))
                    }
                }
            }
        }
    }
}
