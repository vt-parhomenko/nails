package ua.nails.core.data.connectivity

import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.test.UnconfinedTestDispatcher
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.network.ServerStatus
import ua.nails.core.network.UpdateRequired

@OptIn(ExperimentalCoroutinesApi::class)
class DefaultConnectivityMonitorTest {
    private val network = object : NetworkAvailability {
        override val isAvailable = MutableStateFlow(true)
    }
    private val server = object : ServerStatus {
        val reachableState = MutableStateFlow(true)
        override val reachable: StateFlow<Boolean> = reachableState
        override val updateRequired: StateFlow<UpdateRequired?> = MutableStateFlow(null)
        override fun assumeReachable() {
            reachableState.value = true
        }
    }

    @Test
    fun statusCombinesDeviceNetworkAndServerAnswers() = runTest(UnconfinedTestDispatcher()) {
        val monitor = DefaultConnectivityMonitor(network, server, backgroundScope)
        assertTrue(monitor.isOnline)

        server.reachableState.value = false
        assertEquals(ConnectivityStatus.ServerUnreachable, monitor.status.value)
        assertFalse(monitor.isOnline)

        network.isAvailable.value = false
        assertEquals("no network wins", ConnectivityStatus.NoNetwork, monitor.status.value)

        network.isAvailable.value = true
        assertEquals("the old failure is forgotten when the network is back", ConnectivityStatus.Online, monitor.status.value)
    }
}
