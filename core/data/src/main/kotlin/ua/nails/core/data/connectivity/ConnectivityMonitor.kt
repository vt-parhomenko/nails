package ua.nails.core.data.connectivity

import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.filter
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import ua.nails.core.data.ApplicationScope
import ua.nails.core.network.ServerStatus

enum class ConnectivityStatus {
    Online,

    /** The device has no validated network. */
    NoNetwork,

    /** The device is online, but the last call did not reach the server (timeout, Cloudflare 52x…). */
    ServerUnreachable,
}

/**
 * Whether the app can talk to the server now (architecture 10.7). Offline the app is read-only: the screens with
 * a cache ("Сьогодні", "Тиждень") show it under the offline banner («Немає зв’язку»), change buttons are disabled.
 */
interface ConnectivityMonitor {
    val status: StateFlow<ConnectivityStatus>

    val isOnline: Boolean get() = status.value == ConnectivityStatus.Online
}

@Singleton
internal class DefaultConnectivityMonitor @Inject constructor(
    network: NetworkAvailability,
    server: ServerStatus,
    @ApplicationScope scope: CoroutineScope,
) : ConnectivityMonitor {
    override val status: StateFlow<ConnectivityStatus> =
        combine(network.isAvailable, server.reachable, ::statusOf)
            .stateIn(scope, SharingStarted.Eagerly, statusOf(network.isAvailable.value, server.reachable.value))

    init {
        // A failure seen before the network came back says nothing about now: the next call decides.
        scope.launch { network.isAvailable.drop(1).filter { it }.collect { server.assumeReachable() } }
    }

    private fun statusOf(networkAvailable: Boolean, serverReachable: Boolean) = when {
        !networkAvailable -> ConnectivityStatus.NoNetwork
        !serverReachable -> ConnectivityStatus.ServerUnreachable
        else -> ConnectivityStatus.Online
    }
}
