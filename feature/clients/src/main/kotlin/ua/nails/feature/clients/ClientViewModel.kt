package ua.nails.feature.clients

import androidx.annotation.StringRes
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.assisted.Assisted
import dagger.assisted.AssistedFactory
import dagger.assisted.AssistedInject
import dagger.hilt.android.lifecycle.HiltViewModel
import java.time.Clock
import java.time.LocalDate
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
import ua.nails.core.data.ClientsRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.model.Appointment
import ua.nails.core.model.Client
import ua.nails.core.model.ClientMerge
import ua.nails.core.model.MergedClient
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

/** Which change is being sent: its button shows progress, every other change waits. */
enum class ClientBusy { Block, Unblock, Revert }

data class ClientUiState(
    val zone: ZoneId? = null,
    val today: LocalDate? = null,
    /** Null until loaded. */
    val client: Client? = null,
    val isLoading: Boolean = true,
    val loadError: UserError? = null,
    /** Appointments of the client, newest first (GET /clients/{id}/history). */
    val history: List<Appointment> = emptyList(),
    val historyCursor: String? = null,
    val historyLoaded: Boolean = false,
    val historyLoading: Boolean = false,
    val historyError: UserError? = null,
    /** Merges into this client done on this device, for «Роз'єднати». */
    val merges: List<MergedClient> = emptyList(),
    val busy: ClientBusy? = null,
) {
    /** 404: merged into another client, erased or not visible any more. */
    val isGone: Boolean get() = client == null && loadError == UserError.NotFound
}

sealed interface ClientEffect {
    data class ShowError(val error: UserError) : ClientEffect

    /** [arg] fills `%1$s` of [message], if it has one. */
    data class ShowMessage(@param:StringRes val message: Int, val arg: String? = null) : ClientEffect

    /** A validation text of the server (422 `errors`), already in Ukrainian. */
    data class ShowText(val text: String) : ClientEffect
}

/**
 * The client card (architecture 10.4, 7.20): contacts, notes, visit counters, the blacklist with a reason, merges
 * done on this device with «Роз'єднати», the history of appointments. Blacklist and merges are for the owner only
 * (the screen hides them for a studio master; the server answers 403 anyway). Online only: offline the last loaded
 * card stays and every change is disabled.
 */
@HiltViewModel(assistedFactory = ClientViewModel.Factory::class)
class ClientViewModel @AssistedInject constructor(
    @Assisted private val clientId: String,
    sessions: SessionRepository,
    private val clients: ClientsRepository,
    private val refreshes: RefreshCoordinator,
    private val clock: Clock,
) : ViewModel() {

    @AssistedFactory
    interface Factory {
        fun create(clientId: String): ClientViewModel
    }

    private val _state = MutableStateFlow(ClientUiState())
    val state: StateFlow<ClientUiState> = _state.asStateFlow()

    private val _effects = Channel<ClientEffect>(Channel.BUFFERED)
    val effects: Flow<ClientEffect> = _effects.receiveAsFlow()

    private var visibleJob: Job? = null
    private var loadJob: Job? = null
    private var historyJob: Job? = null

    init {
        viewModelScope.launch {
            sessions.session.filterNotNull().collect { session ->
                _state.update { it.copy(zone = session.timeZone, today = LocalDate.now(clock.withZone(session.timeZone))) }
            }
        }
        viewModelScope.launch {
            clients.observeMergesInto(clientId).collect { merges -> _state.update { it.copy(merges = merges) } }
        }
    }

    /** On screen (also back from the edit form, a merge or an appointment): re-read and follow refresh signals. */
    fun onVisible() {
        reload()
        if (visibleJob?.isActive == true) return
        visibleJob = viewModelScope.launch { refreshes.signals.collect { if (it.affectsClients) reload() } }
    }

    fun onHidden() {
        visibleJob?.cancel()
        visibleJob = null
    }

    /** The card and the history again (as many appointments as were shown, at least the first page). */
    fun reload() {
        if (loadJob?.isActive == true) return
        _state.update { it.copy(isLoading = true) }
        loadJob = viewModelScope.launch {
            when (val result = clients.client(clientId)) {
                is ApiResult.Success -> {
                    _state.update { it.copy(client = result.value, isLoading = false, loadError = null) }
                    loadHistory(append = false)
                }
                is ApiResult.Failure -> {
                    val error = result.error.toUserError()
                    _state.update {
                        // 404: merged or erased meanwhile — the old card would only mislead.
                        val gone = error == UserError.NotFound
                        it.copy(isLoading = false, loadError = error, client = if (gone) null else it.client)
                    }
                    if (_state.value.client != null) _effects.send(ClientEffect.ShowError(error))
                }
            }
        }
    }

    fun loadMoreHistory() {
        val state = _state.value
        if (state.historyCursor == null || state.historyLoading) return
        loadHistory(append = true)
    }

    fun retryHistory() = loadHistory(append = false)

    private fun loadHistory(append: Boolean) {
        historyJob?.cancel()
        historyJob = viewModelScope.launch {
            val snapshot = _state.value
            _state.update { it.copy(historyLoading = true, historyError = null) }
            if (append) {
                when (val result = clients.history(clientId, snapshot.historyCursor)) {
                    is ApiResult.Success -> _state.update {
                        it.copy(
                            history = (it.history + result.value.items).distinctBy { appointment -> appointment.id },
                            historyCursor = result.value.nextCursor,
                            historyLoading = false,
                        )
                    }
                    is ApiResult.Failure -> {
                        _state.update { it.copy(historyLoading = false) }
                        _effects.send(ClientEffect.ShowError(result.error.toUserError()))
                    }
                }
                return@launch
            }
            // A re-read loads as much as was shown, so the place in a long history stays.
            val target = snapshot.history.size
            val collected = mutableListOf<Appointment>()
            var cursor: String? = null
            var pages = 0
            do {
                when (val result = clients.history(clientId, cursor)) {
                    is ApiResult.Success -> {
                        collected += result.value.items
                        cursor = result.value.nextCursor
                        pages++
                    }
                    is ApiResult.Failure -> {
                        val error = result.error.toUserError()
                        _state.update { it.copy(historyLoading = false, historyError = if (it.historyLoaded) null else error) }
                        if (_state.value.historyLoaded) _effects.send(ClientEffect.ShowError(error))
                        return@launch
                    }
                }
            } while (cursor != null && collected.size < target && pages < MAX_HISTORY_PAGES)
            _state.update {
                it.copy(
                    history = collected.distinctBy { appointment -> appointment.id },
                    historyCursor = cursor,
                    historyLoaded = true,
                    historyLoading = false,
                    historyError = null,
                )
            }
        }
    }

    /** Blacklist with an optional reason, or a new reason for a blocked client (owner only). */
    fun block(reason: String?) = change(ClientBusy.Block, R.string.client_blocked_message) { clients.block(it.id, reason) }

    fun unblock() = change(ClientBusy.Unblock, R.string.client_unblocked_message) { clients.unblock(it.id) }

    /** «Роз'єднати»: the merged client gets its appointments and contacts back (owner only). */
    fun revertMerge(merge: MergedClient) {
        if (_state.value.busy != null) return
        _state.update { it.copy(busy = ClientBusy.Revert) }
        viewModelScope.launch {
            val result = clients.revertMerge(merge.mergeId)
            _state.update { it.copy(busy = null) }
            when (result) {
                is ApiResult.Success -> {
                    applyRevert(result.value)
                    _effects.send(ClientEffect.ShowMessage(R.string.client_merge_reverted, merge.fromName))
                }
                is ApiResult.Failure -> {
                    if ((result.error as? ApiError.Http)?.status == HTTP_NOT_FOUND) {
                        // The server no longer knows the merge (or this client): the record is already gone.
                        _effects.send(ClientEffect.ShowMessage(R.string.client_merge_not_found))
                        reload()
                    } else {
                        onFailure(result.error)
                    }
                }
            }
        }
    }

    /** Hides the «Роз'єднати» row on this device; nothing changes on the server. */
    fun forgetMerge(merge: MergedClient) {
        viewModelScope.launch { clients.forgetMerge(merge.mergeId) }
    }

    private fun applyRevert(merge: ClientMerge) {
        _state.update { it.copy(client = merge.intoClient) }
        // Appointments of the other client left this history.
        loadHistory(append = false)
    }

    private fun change(busy: ClientBusy, @StringRes success: Int, call: suspend (Client) -> ApiResult<Client>) {
        val client = _state.value.client ?: return
        if (_state.value.busy != null) return
        _state.update { it.copy(busy = busy) }
        viewModelScope.launch {
            val result = call(client)
            _state.update { it.copy(busy = null) }
            when (result) {
                is ApiResult.Success -> {
                    _state.update { it.copy(client = result.value, loadError = null) }
                    _effects.send(ClientEffect.ShowMessage(success))
                }
                is ApiResult.Failure -> onFailure(result.error)
            }
        }
    }

    private suspend fun onFailure(error: ApiError) {
        val fieldError = error.problem?.fieldErrors?.values?.flatten()?.firstOrNull()
        when {
            error.problemCode == ProblemCode.VALIDATION_FAILED && fieldError != null -> _effects.send(ClientEffect.ShowText(fieldError))
            else -> {
                val userError = error.toUserError()
                if (userError == UserError.NotFound || userError == UserError.Stale) reload()
                _effects.send(ClientEffect.ShowError(userError))
            }
        }
    }

    private companion object {
        const val HTTP_NOT_FOUND = 404

        /** A re-read of the history stops here even if more was shown (10 × 20 appointments). */
        const val MAX_HISTORY_PAGES = 10
    }
}
