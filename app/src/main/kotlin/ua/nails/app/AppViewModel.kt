package ua.nails.app

import androidx.lifecycle.ViewModel
import androidx.lifecycle.ViewModelStore
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import javax.inject.Inject
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.filter
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.connectivity.ConnectivityMonitor
import ua.nails.core.data.connectivity.ConnectivityStatus
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.data.refresh.RefreshReason
import ua.nails.core.model.TenantUi
import ua.nails.core.network.ServerStatus

/** Which part of the app is shown. */
sealed interface AppGate {
    data object Loading : AppGate
    data object SignedOut : AppGate

    /** [sessionKey] changes with every sign-in: screen state of one sign-in never leaks into another. */
    data class SignedIn(val sessionKey: String) : AppGate

    /** The server answered 426: only "Оновіть застосунок" (architecture 7.1). */
    data object UpdateRequired : AppGate
}

data class AppUiState(
    val gate: AppGate = AppGate.Loading,
    val tenantUi: TenantUi = TenantUi.Solo,
    val isOnline: Boolean = true,
)

@HiltViewModel
class AppViewModel @Inject constructor(
    private val sessions: SessionRepository,
    connectivity: ConnectivityMonitor,
    serverStatus: ServerStatus,
    refreshes: RefreshCoordinator,
) : ViewModel() {

    val state: StateFlow<AppUiState> =
        combine(sessions.session, serverStatus.updateRequired, connectivity.status) { session, update, status ->
            AppUiState(
                gate = when {
                    update != null -> AppGate.UpdateRequired
                    session == null -> AppGate.SignedOut
                    else -> AppGate.SignedIn(session.key)
                },
                tenantUi = session?.tenantUi ?: TenantUi.Solo,
                isOnline = status == ConnectivityStatus.Online,
            )
        }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(STOP_TIMEOUT_MS), AppUiState())

    private val scopes = ScopedViewModelStores()

    init {
        viewModelScope.launch {
            // Mode, role and masters may have changed on the server since the last start (architecture 10.8).
            if (sessions.session.first() != null) sessions.refreshProfile()
        }
        viewModelScope.launch {
            refreshes.signals
                .filter { it.reason == RefreshReason.Foreground || it.reason == RefreshReason.Reconnected }
                .collect { sessions.refreshProfile() }
        }
    }

    /**
     * ViewModels of the screens shown under [scopeKey] (a sign-in, or signed out). When the key changes the
     * previous screens' ViewModels are cleared, so another account never sees a screen of the previous one.
     * Survives configuration changes together with this ViewModel.
     */
    fun viewModelStoreFor(scopeKey: String): ViewModelStore = scopes.storeFor(scopeKey)

    override fun onCleared() = scopes.clear()

    private companion object {
        const val STOP_TIMEOUT_MS = 5_000L
    }
}

/** One live [ViewModelStore] at a time, for the current scope key. Used on the main thread only. */
internal class ScopedViewModelStores {
    private var key: String? = null
    private var store: ViewModelStore? = null

    fun storeFor(scopeKey: String): ViewModelStore {
        val current = store
        if (current != null && scopeKey == key) return current
        current?.clear()
        return ViewModelStore().also {
            store = it
            key = scopeKey
        }
    }

    fun clear() {
        store?.clear()
        store = null
        key = null
    }
}
