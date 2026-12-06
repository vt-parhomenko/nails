package ua.nails.core.data.refresh

import androidx.lifecycle.ProcessLifecycleOwner
import javax.inject.Inject
import ua.nails.core.data.realtime.RealtimeSubscription

/**
 * Starts the process-wide parts of the data layer from `Application.onCreate` (main thread): refreshes on returning to
 * the foreground and on reconnection (architecture 10.7), and the realtime stream while the app is in the foreground
 * (plan 1.4.7).
 */
internal class DefaultDataLayerStartup @Inject constructor(
    private val refreshes: DefaultRefreshCoordinator,
    private val realtime: RealtimeSubscription,
) : DataLayerStartup {
    override fun start() {
        val lifecycle = ProcessLifecycleOwner.get().lifecycle
        refreshes.start(lifecycle)
        realtime.start(lifecycle)
    }
}
