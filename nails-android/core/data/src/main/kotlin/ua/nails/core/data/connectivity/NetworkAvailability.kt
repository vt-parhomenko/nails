package ua.nails.core.data.connectivity

import android.content.Context
import android.net.ConnectivityManager
import android.net.Network
import android.net.NetworkCapabilities
import dagger.hilt.android.qualifiers.ApplicationContext
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.channels.awaitClose
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.callbackFlow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.stateIn
import ua.nails.core.data.ApplicationScope

/** Whether the device has a usable network, from the system. */
internal interface NetworkAvailability {
    val isAvailable: StateFlow<Boolean>
}

/** Default network with internet that Android has validated (a captive portal is not online yet). */
@Singleton
internal class AndroidNetworkAvailability @Inject constructor(
    @ApplicationContext context: Context,
    @ApplicationScope scope: CoroutineScope,
) : NetworkAvailability {
    private val manager: ConnectivityManager? = context.getSystemService(ConnectivityManager::class.java)

    override val isAvailable: StateFlow<Boolean> = callbackFlow {
        val callback = object : ConnectivityManager.NetworkCallback() {
            override fun onCapabilitiesChanged(network: Network, capabilities: NetworkCapabilities) {
                trySend(capabilities.isUsable())
            }

            override fun onLost(network: Network) {
                trySend(false)
            }
        }
        val manager = manager
        val registered = manager != null && runCatching { manager.registerDefaultNetworkCallback(callback) }.isSuccess
        // Without callbacks (no service, too many callbacks) assume online: requests will tell otherwise.
        trySend(if (registered) current() else true)
        awaitClose { if (registered) manager.unregisterNetworkCallback(callback) }
    }.distinctUntilChanged().stateIn(scope, SharingStarted.Eagerly, current())

    private fun current(): Boolean {
        val manager = manager ?: return true
        return manager.getNetworkCapabilities(manager.activeNetwork ?: return false)?.isUsable() == true
    }

    private fun NetworkCapabilities.isUsable() =
        hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET) &&
            hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED)
}
