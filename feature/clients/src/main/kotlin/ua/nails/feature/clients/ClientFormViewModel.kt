package ua.nails.feature.clients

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
import ua.nails.core.data.ClientsRepository
import ua.nails.core.model.Client
import ua.nails.core.model.ClientChanges
import ua.nails.core.model.NewClient
import ua.nails.core.model.UaPhone
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

enum class ClientField { Name, Phone, Notes }

data class ClientFormUiState(
    val isNew: Boolean,
    /** Edit: the card as loaded (its `version` goes to `If-Match`); null for a new client. */
    val base: Client? = null,
    val isLoading: Boolean = false,
    val loadError: UserError? = null,
    val name: String = "",
    /** National digits after the fixed "+380" (as in the appointment form). */
    val phone: String = "",
    val notes: String = "",
    /** Texts of the server (422 `errors`) under their fields. */
    val fieldErrors: Map<ClientField, String> = emptyMap(),
    val isSaving: Boolean = false,
) {
    val phoneIsValid: Boolean get() = phone.isEmpty() || UaPhone.normalize(phone) != null

    /** What a PATCH sends: only the changed fields, so a concurrent change of another field stays. */
    val changes: ClientChanges
        get() {
            val base = base ?: return ClientChanges()
            val phoneE164 = UaPhone.normalize(phone)
            return ClientChanges(
                displayName = name.trim().takeIf { it != base.displayName },
                phone = (phoneE164 ?: "").takeIf { phoneE164 != base.phone },
                notes = notes.trim().takeIf { it != base.notes.orEmpty() },
            )
        }

    val canSave: Boolean
        get() = !isLoading && loadError == null && !isSaving && name.isNotBlank() && phoneIsValid &&
            name.length <= NAME_MAX_LENGTH && notes.length <= NOTES_MAX_LENGTH && (isNew || !changes.isEmpty)

    companion object {
        /** Server limits (architecture 7.20). */
        const val NAME_MAX_LENGTH = 100
        const val NOTES_MAX_LENGTH = 2000
    }
}

sealed interface ClientFormEffect {
    data class Saved(val clientId: String, val isNew: Boolean) : ClientFormEffect

    data class ShowError(val error: UserError) : ClientFormEffect

    data class ShowText(val text: String) : ClientFormEffect
}

/**
 * New client or the edit of a card (architecture 10.4, 7.20): name, phone (a UA mobile; another client's number is
 * refused by the server with a hint to find or merge them), notes. An edit sends only the changed fields with the
 * card's `version`: if someone changed the client meanwhile (412), the card is re-read, the master's edits stay and
 * they save again knowingly.
 */
@HiltViewModel(assistedFactory = ClientFormViewModel.Factory::class)
class ClientFormViewModel @AssistedInject constructor(
    @Assisted private val key: ClientFormKey,
    private val clients: ClientsRepository,
) : ViewModel() {

    @AssistedFactory
    interface Factory {
        fun create(key: ClientFormKey): ClientFormViewModel
    }

    private val _state = MutableStateFlow(
        ClientFormUiState(isNew = key.clientId == null, isLoading = key.clientId != null, name = key.name.orEmpty()),
    )
    val state: StateFlow<ClientFormUiState> = _state.asStateFlow()

    private val _effects = Channel<ClientFormEffect>(Channel.BUFFERED)
    val effects: Flow<ClientFormEffect> = _effects.receiveAsFlow()

    init {
        if (key.clientId != null) load()
    }

    fun load() {
        val id = key.clientId ?: return
        _state.update { it.copy(isLoading = true, loadError = null) }
        viewModelScope.launch {
            when (val result = clients.client(id)) {
                is ApiResult.Success -> _state.update { it.withBase(result.value, keepEdits = false) }
                is ApiResult.Failure -> _state.update { it.copy(isLoading = false, loadError = result.error.toUserError()) }
            }
        }
    }

    fun onNameChange(value: String) = _state.update { it.copy(name = value, fieldErrors = it.fieldErrors - ClientField.Name) }

    fun onPhoneChange(value: String) =
        _state.update { it.copy(phone = UaPhone.nationalDigits(value), fieldErrors = it.fieldErrors - ClientField.Phone) }

    fun onNotesChange(value: String) = _state.update { it.copy(notes = value, fieldErrors = it.fieldErrors - ClientField.Notes) }

    fun save() {
        val state = _state.value
        if (!state.canSave) return
        _state.update { it.copy(isSaving = true) }
        viewModelScope.launch {
            val base = state.base
            val result = if (base == null) {
                clients.create(NewClient(state.name.trim(), UaPhone.normalize(state.phone), state.notes.trim().ifEmpty { null }))
            } else {
                clients.update(base.id, base.version, state.changes)
            }
            _state.update { it.copy(isSaving = false) }
            when (result) {
                is ApiResult.Success -> _effects.send(ClientFormEffect.Saved(result.value.id, isNew = base == null))
                is ApiResult.Failure -> onFailure(result.error)
            }
        }
    }

    private suspend fun onFailure(error: ApiError) {
        val fieldErrors = error.problem?.fieldErrors.orEmpty()
        when {
            error.problemCode == ProblemCode.VERSION_MISMATCH -> {
                // Someone changed the client meanwhile: take their version, keep what the master typed.
                val id = key.clientId
                if (id != null) {
                    (clients.client(id) as? ApiResult.Success)?.let { fresh -> _state.update { it.withBase(fresh.value, keepEdits = true) } }
                }
                _effects.send(ClientFormEffect.ShowError(UserError.Stale))
            }
            error.problemCode == ProblemCode.VALIDATION_FAILED && fieldErrors.isNotEmpty() -> {
                val byField = fieldErrors.mapNotNull { (name, messages) ->
                    val field = fieldOf(name) ?: return@mapNotNull null
                    messages.firstOrNull()?.let { field to it }
                }.toMap()
                _state.update { it.copy(fieldErrors = byField) }
                if (byField.isEmpty()) fieldErrors.values.flatten().firstOrNull()?.let { _effects.send(ClientFormEffect.ShowText(it)) }
            }
            else -> _effects.send(ClientFormEffect.ShowError(error.toUserError()))
        }
    }

    private fun ClientFormUiState.withBase(client: Client, keepEdits: Boolean): ClientFormUiState {
        val previous = base
        val phoneDigits = client.phone?.let(UaPhone::nationalDigits).orEmpty()
        // With keepEdits, a field the master changed keeps its text; an untouched one shows the new value.
        fun pick(current: String, old: String?, fresh: String) = if (keepEdits && previous != null && current != old) current else fresh
        return copy(
            base = client,
            isLoading = false,
            loadError = null,
            name = pick(name, previous?.displayName, client.displayName),
            phone = pick(phone, previous?.phone?.let(UaPhone::nationalDigits).orEmpty(), phoneDigits),
            notes = pick(notes, previous?.notes.orEmpty(), client.notes.orEmpty()),
        )
    }

    private fun fieldOf(name: String): ClientField? = when (name) {
        "display_name" -> ClientField.Name
        "phone" -> ClientField.Phone
        "notes" -> ClientField.Notes
        else -> null
    }
}
