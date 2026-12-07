package ua.nails.app

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.HasDefaultViewModelProviderFactory
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.ViewModelStore
import androidx.lifecycle.ViewModelStoreOwner
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.CreationExtras
import androidx.lifecycle.viewmodel.compose.LocalViewModelStoreOwner
import ua.nails.app.navigation.AppLink
import ua.nails.app.navigation.MainScaffold
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.NetworkStatus
import ua.nails.core.ui.tenant.LocalTenantUi
import ua.nails.core.ui.update.UpdateRequiredScreen
import ua.nails.feature.auth.LoginRoute

/**
 * Root of the UI (architecture 10.3): "Оновіть застосунок" over everything, otherwise sign-in or the tabs.
 * Provides the network status (read-only offline, 10.7) and solo/studio controls (`TenantUi`, 10.8) to all screens.
 */
@Composable
fun NailsApp(
    onUpdateApp: () -> Unit,
    viewModel: AppViewModel = hiltViewModel(),
    pendingLink: AppLink? = null,
    onLinkOpened: () -> Unit = {},
) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    CompositionLocalProvider(
        LocalNetworkStatus provides NetworkStatus(isOnline = state.isOnline),
        LocalTenantUi provides state.tenantUi,
    ) {
        when (val gate = state.gate) {
            AppGate.Loading -> Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
            AppGate.UpdateRequired -> UpdateRequiredScreen(onUpdate = onUpdateApp)
            AppGate.SignedOut -> ScopedViewModels(viewModel.viewModelStoreFor(SIGNED_OUT_SCOPE)) { LoginRoute() }
            // A link waits while signed out and opens right after sign-in.
            is AppGate.SignedIn -> ScopedViewModels(viewModel.viewModelStoreFor(gate.sessionKey)) {
                MainScaffold(pendingLink = pendingLink, onLinkOpened = onLinkOpened)
            }
        }
    }
}

/** Screens under [content] keep their ViewModels in [store] instead of the activity's store. */
@Composable
private fun ScopedViewModels(store: ViewModelStore, content: @Composable () -> Unit) {
    val parent = checkNotNull(LocalViewModelStoreOwner.current) { "No ViewModelStoreOwner" }
    val owner = remember(store, parent) { ScopedViewModelStoreOwner(store, parent) }
    CompositionLocalProvider(LocalViewModelStoreOwner provides owner, content = content)
}

/** Own store, the activity's factory and creation extras (Hilt and SavedStateHandle need them). */
private class ScopedViewModelStoreOwner(
    override val viewModelStore: ViewModelStore,
    private val parent: ViewModelStoreOwner,
) : ViewModelStoreOwner, HasDefaultViewModelProviderFactory {
    override val defaultViewModelProviderFactory: ViewModelProvider.Factory
        get() = (parent as HasDefaultViewModelProviderFactory).defaultViewModelProviderFactory

    override val defaultViewModelCreationExtras: CreationExtras
        get() = (parent as HasDefaultViewModelProviderFactory).defaultViewModelCreationExtras
}

private const val SIGNED_OUT_SCOPE = "signed-out"
