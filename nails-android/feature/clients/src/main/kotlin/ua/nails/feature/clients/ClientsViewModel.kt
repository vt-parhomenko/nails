package ua.nails.feature.clients

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import java.time.LocalDate
import javax.inject.Inject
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
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.data.refresh.RefreshSignal
import ua.nails.core.model.Client
import ua.nails.core.network.ApiResult
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

enum class ClientsFilter { All, Blocked }

/** What a list answer was asked for: another filter or search replaces the list instead of extending it. */
data class ClientsRequest(val filter: ClientsFilter, val query: String?)

data class ClientsUiState(
    val filter: ClientsFilter = ClientsFilter.All,
    /** As typed. The server searches from [ClientsRepository.MIN_QUERY_LENGTH] characters; shorter — the whole list. */
    val query: String = "",
    val clients: List<Client> = emptyList(),
    /** What [clients] answer; null before the first answer. */
    val shown: ClientsRequest? = null,
    val nextCursor: String? = null,
    val isLoading: Boolean = false,
    val isLoadingMore: Boolean = false,
    /** The list could not be loaded and there is nothing to show for [request]. */
    val error: UserError? = null,
) {
    val request: ClientsRequest get() = ClientsRequest(filter, searchQuery(query))

    val isSearch: Boolean get() = request.query != null
}

/**
 * Whether a refresh signal concerns clients: anything (foreground, network back, push) or the calendar — new
 * appointments bring new clients and change visit counters. Conversations and notifications do not.
 */
internal val RefreshSignal.affectsClients: Boolean
    get() = scope.affectsCalendar(LocalDate.MIN, LocalDate.MAX)

/** The query the server gets, or null for the whole list. */
internal fun searchQuery(typed: String): String? = typed.trim().takeIf { it.length >= ClientsRepository.MIN_QUERY_LENGTH }

sealed interface ClientsEffect {
    data class ShowError(val error: UserError) : ClientsEffect
}

/**
 * «Клієнти» (architecture 10.4): the list by name in pages, search by name, its everyday forms and phone digits on
 * the server ("Лєна" finds Олена, 7.20), the blacklist filter. Online only; a studio master gets their own clients.
 */
@HiltViewModel
class ClientsViewModel @Inject constructor(
    private val clients: ClientsRepository,
    private val refreshes: RefreshCoordinator,
) : ViewModel() {

    private val _state = MutableStateFlow(ClientsUiState())
    val state: StateFlow<ClientsUiState> = _state.asStateFlow()

    private val _effects = Channel<ClientsEffect>(Channel.BUFFERED)
    val effects: Flow<ClientsEffect> = _effects.receiveAsFlow()

    private var loadJob: Job? = null
    private var visibleJob: Job? = null

    /** On screen (also back from a card): re-read and follow refresh signals while visible. */
    fun onVisible() {
        reload()
        if (visibleJob?.isActive == true) return
        visibleJob = viewModelScope.launch { refreshes.signals.collect { if (it.affectsClients) reload() } }
    }

    fun onHidden() {
        visibleJob?.cancel()
        visibleJob = null
    }

    fun onQueryChange(query: String) {
        val before = _state.value.request
        _state.update { it.copy(query = query) }
        if (_state.value.request == before) return
        load(append = false, debounce = true)
    }

    fun selectFilter(filter: ClientsFilter) {
        if (filter == _state.value.filter) return
        _state.update { it.copy(filter = filter) }
        load(append = false, debounce = false)
    }

    fun reload() = load(append = false, debounce = false)

    /** The next page of the whole list; a search has only one. */
    fun loadMore() {
        val state = _state.value
        if (state.nextCursor == null || state.isLoading || state.isLoadingMore || state.shown != state.request) return
        load(append = true, debounce = false)
    }

    private fun load(append: Boolean, debounce: Boolean) {
        loadJob?.cancel()
        loadJob = viewModelScope.launch {
            if (debounce) delay(SEARCH_DEBOUNCE_MS)
            val snapshot = _state.value
            val request = snapshot.request
            val blocked = request.filter == ClientsFilter.Blocked
            if (append) {
                _state.update { it.copy(isLoadingMore = true) }
                when (val result = clients.clients(request.query, blocked, snapshot.nextCursor)) {
                    is ApiResult.Success -> _state.update {
                        it.copy(
                            clients = (it.clients + result.value.items).distinctBy { client -> client.id },
                            nextCursor = result.value.nextCursor,
                            isLoadingMore = false,
                        )
                    }
                    is ApiResult.Failure -> {
                        _state.update { it.copy(isLoadingMore = false) }
                        _effects.send(ClientsEffect.ShowError(result.error.toUserError()))
                    }
                }
                return@launch
            }
            // A re-read of the same list loads as much as was shown, so a return from a card keeps the place.
            val sameList = snapshot.shown == request
            val target = if (sameList) snapshot.clients.size else 0
            // A cancelled "next page" (a refresh came meanwhile) is simply loaded again with the rest.
            _state.update {
                if (sameList) {
                    it.copy(isLoading = true, isLoadingMore = false)
                } else {
                    it.copy(isLoading = true, isLoadingMore = false, clients = emptyList(), shown = null, nextCursor = null, error = null)
                }
            }
            val collected = mutableListOf<Client>()
            var cursor: String? = null
            var pages = 0
            do {
                when (val result = clients.clients(request.query, blocked, cursor)) {
                    is ApiResult.Success -> {
                        collected += result.value.items
                        cursor = result.value.nextCursor
                        pages++
                    }
                    is ApiResult.Failure -> {
                        val error = result.error.toUserError()
                        _state.update { it.copy(isLoading = false, error = if (it.clients.isEmpty()) error else null) }
                        if (_state.value.clients.isNotEmpty()) _effects.send(ClientsEffect.ShowError(error))
                        return@launch
                    }
                }
            } while (cursor != null && collected.size < target && pages < MAX_RELOAD_PAGES)
            _state.update {
                it.copy(
                    clients = collected.distinctBy { client -> client.id },
                    shown = request,
                    nextCursor = cursor,
                    isLoading = false,
                    error = null,
                )
            }
        }
    }

    companion object {
        const val SEARCH_DEBOUNCE_MS = 300L

        /** A re-read stops here even if more was shown (10 × 50 clients). */
        private const val MAX_RELOAD_PAGES = 10
    }
}
