package ua.nails.app

import androidx.lifecycle.ViewModel
import androidx.lifecycle.ViewModelProvider
import app.cash.turbine.test
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotSame
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.data.connectivity.ConnectivityStatus
import ua.nails.core.data.refresh.RefreshReason
import ua.nails.core.data.refresh.RefreshSignal
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Session
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.network.ServerStatus
import ua.nails.core.network.UpdateRequired
import ua.nails.core.testing.FakeConnectivityMonitor
import ua.nails.core.testing.FakeRefreshCoordinator
import ua.nails.core.testing.FakeSessionRepository
import ua.nails.core.testing.MainDispatcherRule

/** What part of the app is shown and when the profile is re-read (architecture 10.13), with Turbine. */
class AppViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val signedIn = Session(
        userName = "Олена",
        tenantName = "Студія",
        timeZone = Session.DEFAULT_TIME_ZONE,
        tenantUi = TenantUi(TenantMode.Studio, MembershipRole.Owner),
        key = "k1",
    )
    private val sessions = FakeSessionRepository(null)
    private val connectivity = FakeConnectivityMonitor()
    private val serverStatus = FakeServerStatus()
    private val refreshes = FakeRefreshCoordinator()

    private fun viewModel() = AppViewModel(sessions, connectivity, serverStatus, refreshes)

    @Test
    fun theGateFollowsSignInSignOutAndUpdateRequired() = runTest {
        val vm = viewModel()

        vm.state.test {
            assertEquals(AppGate.SignedOut, awaitItem().gate)

            sessions.state.value = signedIn
            val inside = awaitItem()
            assertEquals(AppGate.SignedIn("k1"), inside.gate)
            assertTrue("studio controls for the owner", inside.tenantUi.showsStudioControls)

            sessions.state.value = signedIn.copy(key = "k2")
            assertEquals("another sign-in is another gate", AppGate.SignedIn("k2"), awaitItem().gate)

            serverStatus.update.value = UpdateRequired(minAppVersion = 7)
            assertEquals(AppGate.UpdateRequired, awaitItem().gate)

            serverStatus.update.value = null
            sessions.state.value = null
            val out = expectMostRecentItem()
            assertEquals(AppGate.SignedOut, out.gate)
            assertEquals(TenantUi.Solo, out.tenantUi)
        }
    }

    @Test
    fun offlineIsAnythingButOnline() = runTest {
        val vm = viewModel()

        vm.state.test {
            assertTrue(awaitItem().isOnline)
            connectivity.state.value = ConnectivityStatus.ServerUnreachable
            assertEquals(false, awaitItem().isOnline)
            connectivity.state.value = ConnectivityStatus.NoNetwork
            expectNoEvents()
            connectivity.state.value = ConnectivityStatus.Online
            assertTrue(awaitItem().isOnline)
        }
    }

    @Test
    fun theProfileIsReReadAtStartOnReturnAndOnReconnectOnly() = runTest {
        sessions.state.value = signedIn
        viewModel()
        assertEquals("at start with a session", 1, sessions.refreshProfileCalls)

        refreshes.emit(RefreshSignal(RefreshReason.Foreground))
        refreshes.emit(RefreshSignal(RefreshReason.Reconnected))
        refreshes.emit(RefreshSignal(RefreshReason.Realtime))
        refreshes.emit(RefreshSignal(RefreshReason.Push))

        assertEquals(3, sessions.refreshProfileCalls)
    }

    @Test
    fun signedOutAtStartReadsNoProfile() = runTest {
        viewModel()

        assertEquals(0, sessions.refreshProfileCalls)
    }

    @Test
    fun screenViewModelsLiveForOneSignInOnly() {
        val vm = viewModel()
        val first = vm.viewModelStoreFor("k1")
        val screen = ViewModelProvider.create(first, ViewModelProvider.NewInstanceFactory())[Probe::class.java]

        assertSame("the same sign-in keeps its store", first, vm.viewModelStoreFor("k1"))
        val second = vm.viewModelStoreFor("k2")

        assertNotSame(first, second)
        assertTrue("screens of the previous sign-in are cleared", screen.cleared)
    }

    class Probe : ViewModel() {
        var cleared = false

        override fun onCleared() {
            cleared = true
        }
    }

    private class FakeServerStatus : ServerStatus {
        val update = MutableStateFlow<UpdateRequired?>(null)
        override val reachable: StateFlow<Boolean> = MutableStateFlow(true)
        override val updateRequired: StateFlow<UpdateRequired?> = update

        override fun assumeReachable() = Unit
    }
}
