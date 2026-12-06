package ua.nails.feature.settings

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.assisted.Assisted
import dagger.assisted.AssistedFactory
import dagger.assisted.AssistedInject
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import ua.nails.core.data.StaffRepository
import ua.nails.core.model.Patch
import ua.nails.core.model.StaffChanges
import ua.nails.core.model.StaffDetails
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

enum class StaffField { Name, Bio, Color, Active }

data class StaffEditUiState(
    /** The master as loaded or last saved; its `version` goes to `If-Match`. */
    val base: StaffDetails? = null,
    val isLoading: Boolean = true,
    val loadError: UserError? = null,
    val name: String = "",
    val bio: String = "",
    /** `#rrggbb` or empty — no color. */
    val color: String = "",
    val isBookable: Boolean = true,
    val isActive: Boolean = true,
    /** Texts of the server (422 `errors`) under their fields. */
    val fieldErrors: Map<StaffField, String> = emptyMap(),
    val isSaving: Boolean = false,
) {
    val colorIsValid: Boolean get() = color.isEmpty() || StaffDetails.isColor(color)

    /** Only what the owner changed: a concurrent change of another field stays. */
    val changes: StaffChanges
        get() {
            val base = base ?: return StaffChanges()
            return StaffChanges(
                displayName = name.trim().takeIf { it != base.displayName },
                bio = bio.trim().takeIf { it != base.bio.orEmpty() }?.let { Patch(it.ifEmpty { null }) },
                color = color.trim().lowercase().takeIf { it != base.color.orEmpty().lowercase() }?.let { Patch(it.ifEmpty { null }) },
                isBookable = isBookable.takeIf { it != base.isBookable },
                isActive = isActive.takeIf { it != base.isActive },
            )
        }

    val canSave: Boolean
        get() = base != null && !isSaving && name.isNotBlank() && colorIsValid && !changes.isEmpty
}

sealed interface StaffEditEffect {
    data object Saved : StaffEditEffect

    data class ShowError(val error: UserError) : StaffEditEffect

    data class ShowText(val text: String) : StaffEditEffect
}

/**
 * «Майстер» (architecture 10.4, 10.8): the name clients see, a few words about the master, the calendar color, online
 * booking and whether the master works in the studio (`PATCH /staff/{id}` with `If-Match`, only the changed fields).
 * There is no `GET /staff/{id}`: the master is taken from `GET /staff`. 412 — re-read, the owner's edits stay; switching
 * off yourself or the last active master — the server's text (422 `errors.is_active`).
 */
@HiltViewModel(assistedFactory = StaffEditViewModel.Factory::class)
class StaffEditViewModel @AssistedInject constructor(
    @Assisted private val staffId: String,
    private val repository: StaffRepository,
) : ViewModel() {

    @AssistedFactory
    interface Factory {
        fun create(staffId: String): StaffEditViewModel
    }

    private val _state = MutableStateFlow(StaffEditUiState())
    val state: StateFlow<StaffEditUiState> = _state.asStateFlow()

    private val _effects = Channel<StaffEditEffect>(Channel.BUFFERED)
    val effects: Flow<StaffEditEffect> = _effects.receiveAsFlow()

    init {
        load()
    }

    fun load() {
        _state.update { it.copy(isLoading = true, loadError = null) }
        viewModelScope.launch {
            when (val result = fetch()) {
                is ApiResult.Success -> _state.update { it.withBase(result.value, keepEdits = false) }
                is ApiResult.Failure -> _state.update { it.copy(isLoading = false, loadError = result.error.toUserError()) }
            }
        }
    }

    fun onName(value: String) = edit(StaffField.Name) { copy(name = value.replace('\n', ' ').take(StaffDetails.NAME_MAX)) }

    fun onBio(value: String) = edit(StaffField.Bio) { copy(bio = value.take(StaffDetails.BIO_MAX)) }

    fun onColor(value: String) = edit(StaffField.Color) { copy(color = value.trim().take(COLOR_LENGTH)) }

    fun onBookable(value: Boolean) = _state.update { it.copy(isBookable = value) }

    fun onActive(value: Boolean) = edit(StaffField.Active) { copy(isActive = value) }

    private fun edit(field: StaffField, change: StaffEditUiState.() -> StaffEditUiState) =
        _state.update { it.change().copy(fieldErrors = it.fieldErrors - field) }

    fun save() {
        val state = _state.value
        val base = state.base ?: return
        if (!state.canSave) return
        _state.update { it.copy(isSaving = true) }
        viewModelScope.launch {
            val result = repository.update(base.id, base.version, state.changes)
            _state.update { it.copy(isSaving = false) }
            when (result) {
                is ApiResult.Success -> {
                    _state.update { it.withBase(result.value, keepEdits = false) }
                    _effects.send(StaffEditEffect.Saved)
                }
                is ApiResult.Failure -> onFailure(result.error)
            }
        }
    }

    private suspend fun fetch(): ApiResult<StaffDetails> = when (val result = repository.staff()) {
        is ApiResult.Success -> result.value.firstOrNull { it.id == staffId }?.let { ApiResult.Success(it) }
            ?: ApiResult.Failure(ApiError.Http(HTTP_NOT_FOUND, problem = null))
        is ApiResult.Failure -> result
    }

    private suspend fun onFailure(error: ApiError) {
        val fieldErrors = error.problem?.fieldErrors.orEmpty()
        when {
            error.problemCode == ProblemCode.VERSION_MISMATCH -> {
                (fetch() as? ApiResult.Success)?.let { fresh -> _state.update { it.withBase(fresh.value, keepEdits = true) } }
                _effects.send(StaffEditEffect.ShowError(UserError.Stale))
            }
            error.problemCode == ProblemCode.VALIDATION_FAILED && fieldErrors.isNotEmpty() -> {
                val byField = fieldErrors.mapNotNull { (key, messages) -> fieldOf(key)?.let { field -> messages.firstOrNull()?.let { field to it } } }.toMap()
                _state.update { it.copy(fieldErrors = byField) }
                if (byField.isEmpty()) fieldErrors.values.flatten().firstOrNull()?.let { _effects.send(StaffEditEffect.ShowText(it)) }
            }
            else -> _effects.send(StaffEditEffect.ShowError(error.toUserError()))
        }
    }

    private fun StaffEditUiState.withBase(master: StaffDetails, keepEdits: Boolean): StaffEditUiState {
        val previous = base
        fun pick(current: String, old: String?, fresh: String?) =
            if (keepEdits && previous != null && current != old.orEmpty()) current else fresh.orEmpty()
        fun pick(current: Boolean, old: Boolean?, fresh: Boolean) = if (keepEdits && previous != null && current != old) current else fresh
        return copy(
            base = master,
            isLoading = false,
            loadError = null,
            name = pick(name, previous?.displayName, master.displayName),
            bio = pick(bio, previous?.bio, master.bio),
            color = pick(color, previous?.color, master.color),
            isBookable = pick(isBookable, previous?.isBookable, master.isBookable),
            isActive = pick(isActive, previous?.isActive, master.isActive),
        )
    }

    private fun fieldOf(key: String): StaffField? = when (key) {
        "display_name" -> StaffField.Name
        "bio" -> StaffField.Bio
        "color" -> StaffField.Color
        "is_active" -> StaffField.Active
        else -> null
    }

    private companion object {
        const val COLOR_LENGTH = 7
        const val HTTP_NOT_FOUND = 404
    }
}
