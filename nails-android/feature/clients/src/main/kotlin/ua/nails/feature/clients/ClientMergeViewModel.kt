package ua.nails.feature.clients

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.assisted.Assisted
import dagger.assisted.AssistedFactory
import dagger.assisted.AssistedInject
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import ua.nails.core.data.ClientsRepository
import ua.nails.core.model.Client
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

data class ClientMergeUiState(
    /** The card the other client merges into: it stays, with its name. */
    val target: Client? = null,
    val isLoading: Boolean = true,
    val loadError: UserError? = null,
    val query: String = "",
    /** Candidates: the search (or the start of the list), without [target]. */
    val results: List<Client> = emptyList(),
    val isSearching: Boolean = false,
    val searchError: UserError? = null,
    /** Chosen and waiting for the confirmation. */
    val selected: Client? = null,
    val isMerging: Boolean = false,
)

sealed interface ClientMergeEffect {
    /** Done: back to the card of [intoClientId], which now shows «Об'єднано з …» and «Роз'єднати». */
    data class Merged(val intoClientId: String) : ClientMergeEffect

    data class ShowError(val error: UserError) : ClientMergeEffect

    data class ShowText(val text: String) : ClientMergeEffect
}

/**
 * «Об'єднати» (architecture 4.5, 7.20; owner only): the master picks the client to merge into the card they came from.
 * The search starts with the first word of the card's name, so the likely duplicates ("Лена" for Олена) are there at
 * once. The chosen client's appointments, consents and missing contacts move into the card; its own card disappears.
 */
@HiltViewModel(assistedFactory = ClientMergeViewModel.Factory::class)
class ClientMergeViewModel @AssistedInject constructor(
    @Assisted private val clientId: String,
    private val clients: ClientsRepository,
) : ViewModel() {

    @AssistedFactory
    interface Factory {
        fun create(clientId: String): ClientMergeViewModel
    }

    private val _state = MutableStateFlow(ClientMergeUiState())
    val state: StateFlow<ClientMergeUiState> = _state.asStateFlow()

    private val _effects = Channel<ClientMergeEffect>(Channel.BUFFERED)
    val effects: Flow<ClientMergeEffect> = _effects.receiveAsFlow()

    private var searchJob: Job? = null

    init {
        load()
    }

    fun load() {
        _state.update { it.copy(isLoading = true, loadError = null) }
        viewModelScope.launch {
            when (val result = clients.client(clientId)) {
                is ApiResult.Success -> {
                    val firstWord = result.value.displayName.trim().substringBefore(' ')
                    _state.update { it.copy(target = result.value, isLoading = false, query = firstWord) }
                    search(debounce = false)
                }
                is ApiResult.Failure -> _state.update { it.copy(isLoading = false, loadError = result.error.toUserError()) }
            }
        }
    }

    fun onQueryChange(query: String) {
        val before = searchQuery(_state.value.query)
        _state.update { it.copy(query = query) }
        if (searchQuery(query) != before) search(debounce = true)
    }

    fun retrySearch() = search(debounce = false)

    fun select(client: Client) = _state.update { it.copy(selected = client) }

    fun dismiss() = _state.update { it.copy(selected = null) }

    fun confirm() {
        val state = _state.value
        val target = state.target ?: return
        val from = state.selected ?: return
        if (state.isMerging) return
        _state.update { it.copy(isMerging = true) }
        viewModelScope.launch {
            val result = clients.merge(from, target.id)
            _state.update { it.copy(isMerging = false, selected = null) }
            when (result) {
                is ApiResult.Success -> _effects.send(ClientMergeEffect.Merged(result.value.intoClientId))
                is ApiResult.Failure -> onFailure(result.error)
            }
        }
    }

    private fun search(debounce: Boolean) {
        searchJob?.cancel()
        searchJob = viewModelScope.launch {
            if (debounce) delay(ClientsViewModel.SEARCH_DEBOUNCE_MS)
            _state.update { it.copy(isSearching = true, searchError = null) }
            when (val result = clients.clients(searchQuery(_state.value.query), blockedOnly = false, cursor = null, pageSize = RESULTS)) {
                is ApiResult.Success -> _state.update {
                    it.copy(results = result.value.items.filter { client -> client.id != clientId }, isSearching = false)
                }
                is ApiResult.Failure -> _state.update { it.copy(isSearching = false, searchError = result.error.toUserError()) }
            }
        }
    }

    private suspend fun onFailure(error: ApiError) {
        val fieldError = error.problem?.fieldErrors?.values?.flatten()?.firstOrNull()
        if (error.problemCode == ProblemCode.VALIDATION_FAILED && fieldError != null) {
            // "Цього клієнта вже об'єднано з іншим або видалено" and the like: the list is stale.
            _effects.send(ClientMergeEffect.ShowText(fieldError))
            search(debounce = false)
            return
        }
        val userError = error.toUserError()
        if (userError == UserError.NotFound) search(debounce = false)
        _effects.send(ClientMergeEffect.ShowError(userError))
    }

    private companion object {
        const val RESULTS = 30
    }
}
