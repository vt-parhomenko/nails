package ua.nails.feature.services

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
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
import ua.nails.core.data.ServicesRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.model.CatalogCategory
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceChanges
import ua.nails.core.network.ApiResult
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

/** Services of one catalog category ([categoryId] null — «Інше»), in their order. */
data class ServiceGroup(val categoryId: String?, val title: String?, val services: List<Service>)

data class ServicesUiState(
    /** Services are shared by the studio: only the owner changes them (architecture 7.16). */
    val isOwner: Boolean = false,
    val services: List<Service> = emptyList(),
    val categories: List<CatalogCategory> = emptyList(),
    val isLoading: Boolean = false,
    val loaded: Boolean = false,
    val loadError: UserError? = null,
    /** A quick change (order, on/off) is being sent: the list waits for it. */
    val isBusy: Boolean = false,
) {
    /** By catalog category in catalog order, «Інше» last; inside — by position, then name. */
    val groups: List<ServiceGroup>
        get() {
            val known = categories.associateBy { it.id }
            val byCategory = ordered.groupBy { service -> service.catalogCategoryId?.takeIf { it in known } }
            return categories.mapNotNull { category -> byCategory[category.id]?.let { ServiceGroup(category.id, category.name, it) } } +
                listOfNotNull(byCategory[null]?.let { ServiceGroup(null, null, it) })
        }

    val ordered: List<Service> get() = services.sortedWith(compareBy({ it.position }, { it.name }))
}

sealed interface ServicesEffect {
    data class ShowError(val error: UserError) : ServicesEffect
}

/**
 * «Послуги» (architecture 10.4): the services by catalog category with their order, «вимкнена» and «лише вручну».
 * The owner changes the order and turns services on and off right in the list; the rest is in the form. Every change
 * bumps `calendar_version` on the server, so the booking page shows it at once (6.8). Online only.
 */
@HiltViewModel
class ServicesViewModel @Inject constructor(
    sessions: SessionRepository,
    private val repository: ServicesRepository,
) : ViewModel() {

    private val _state = MutableStateFlow(ServicesUiState())
    val state: StateFlow<ServicesUiState> = _state.asStateFlow()

    private val _effects = Channel<ServicesEffect>(Channel.BUFFERED)
    val effects: Flow<ServicesEffect> = _effects.receiveAsFlow()

    private var loadJob: Job? = null

    init {
        viewModelScope.launch {
            sessions.session.filterNotNull().collect { session -> _state.update { it.copy(isOwner = session.tenantUi.isOwner) } }
        }
    }

    /** On screen (also back from the form). */
    fun onVisible() = reload()

    fun reload() {
        loadJob?.cancel()
        _state.update { it.copy(isLoading = true) }
        loadJob = viewModelScope.launch {
            val services = async { repository.services() }
            // The catalog only names the groups: without it the list still shows, in one group.
            val catalog = async { repository.catalog() }
            when (val result = services.await()) {
                is ApiResult.Success -> _state.update {
                    it.copy(
                        services = result.value,
                        categories = (catalog.await() as? ApiResult.Success)?.value ?: it.categories,
                        isLoading = false,
                        loaded = true,
                        loadError = null,
                    )
                }
                is ApiResult.Failure -> {
                    val error = result.error.toUserError()
                    val shown = _state.value.loaded
                    _state.update { it.copy(isLoading = false, loadError = if (shown) null else error) }
                    if (shown) _effects.send(ServicesEffect.ShowError(error))
                }
            }
        }
    }

    fun moveUp(serviceId: String) = move(serviceId, -1)

    fun moveDown(serviceId: String) = move(serviceId, 1)

    fun setActive(serviceId: String, active: Boolean) = change(serviceId) { ServiceChanges(isActive = active) }

    fun setOnline(serviceId: String, online: Boolean) = change(serviceId) { ServiceChanges(isBookableOnline = online) }

    /**
     * Swaps the service with its neighbour in the group. Positions are shared by all services, so the whole list gets
     * positions 1…n in the new order and only the services whose position changed are sent.
     */
    private fun move(serviceId: String, by: Int) {
        val state = _state.value
        if (state.isBusy || !state.isOwner) return
        val group = state.groups.firstOrNull { g -> g.services.any { it.id == serviceId } }?.services ?: return
        val index = group.indexOfFirst { it.id == serviceId }
        val neighbour = group.getOrNull(index + by) ?: return
        val order = state.ordered.toMutableList()
        val a = order.indexOfFirst { it.id == serviceId }
        val b = order.indexOfFirst { it.id == neighbour.id }
        order[a] = neighbour
        order[b] = group[index]
        val updates = order.mapIndexedNotNull { i, service -> (i + 1).takeIf { it != service.position }?.let { service to it } }
        send(updates.map { (service, position) -> service to ServiceChanges(position = position) })
    }

    private fun change(serviceId: String, changes: () -> ServiceChanges) {
        val state = _state.value
        if (state.isBusy || !state.isOwner) return
        val service = state.services.firstOrNull { it.id == serviceId } ?: return
        send(listOf(service to changes()))
    }

    private fun send(updates: List<Pair<Service, ServiceChanges>>) {
        if (updates.isEmpty()) return
        _state.update { it.copy(isBusy = true) }
        viewModelScope.launch {
            for ((service, changes) in updates) {
                when (val result = repository.update(service.id, service.version, changes)) {
                    is ApiResult.Success -> _state.update { s -> s.copy(services = s.services.map { if (it.id == service.id) result.value else it }) }
                    is ApiResult.Failure -> {
                        // 412 or anything else: show what the server has now.
                        _state.update { it.copy(isBusy = false) }
                        _effects.send(ServicesEffect.ShowError(result.error.toUserError()))
                        reload()
                        return@launch
                    }
                }
            }
            _state.update { it.copy(isBusy = false) }
        }
    }
}
