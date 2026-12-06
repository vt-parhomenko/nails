package ua.nails.core.ui.network

import androidx.compose.runtime.Immutable
import androidx.compose.runtime.staticCompositionLocalOf

/**
 * Whether the app can talk to the server now, provided by `:app` from `ConnectivityMonitor` (architecture 10.7).
 * Offline the app is read-only: every button that changes data uses [canEdit] for `enabled`; reading, cached
 * screens, sign-out and "Поділитись" keep working.
 */
@Immutable
data class NetworkStatus(val isOnline: Boolean) {
    val canEdit: Boolean get() = isOnline
}

val LocalNetworkStatus = staticCompositionLocalOf { NetworkStatus(isOnline = true) }
