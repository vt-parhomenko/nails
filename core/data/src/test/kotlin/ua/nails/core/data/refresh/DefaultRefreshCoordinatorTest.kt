package ua.nails.core.data.refresh

import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleOwner
import androidx.lifecycle.LifecycleRegistry
import app.cash.turbine.test
import java.time.LocalDate
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.UnconfinedTestDispatcher
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.data.connectivity.ConnectivityMonitor
import ua.nails.core.data.connectivity.ConnectivityStatus

@OptIn(ExperimentalCoroutinesApi::class)
class DefaultRefreshCoordinatorTest {
    private val status = MutableStateFlow(ConnectivityStatus.Online)
    private val connectivity = object : ConnectivityMonitor {
        override val status = this@DefaultRefreshCoordinatorTest.status
    }
    private val owner = object : LifecycleOwner {
        override val lifecycle = LifecycleRegistry.createUnsafe(this)
    }

    private fun TestScope.coordinator() =
        DefaultRefreshCoordinator(connectivity, backgroundScope).also { it.start(owner.lifecycle) }

    @Test
    fun returningToTheForegroundAsksToReloadButTheColdStartDoesNot() = runTest(UnconfinedTestDispatcher()) {
        val coordinator = coordinator()
        coordinator.signals.test {
            owner.lifecycle.currentState = Lifecycle.State.STARTED
            expectNoEvents()

            owner.lifecycle.currentState = Lifecycle.State.CREATED
            owner.lifecycle.currentState = Lifecycle.State.STARTED
            assertEquals(RefreshSignal(RefreshReason.Foreground), awaitItem())
        }
    }

    @Test
    fun networkBackAsksToReloadButServerRecoveryAfterAnAnswerDoesNot() = runTest(UnconfinedTestDispatcher()) {
        val coordinator = coordinator()
        coordinator.signals.test {
            status.value = ConnectivityStatus.NoNetwork
            expectNoEvents()
            status.value = ConnectivityStatus.Online
            assertEquals(RefreshSignal(RefreshReason.Reconnected), awaitItem())

            // The screen's own request answered: it already has fresh data.
            status.value = ConnectivityStatus.ServerUnreachable
            status.value = ConnectivityStatus.Online
            expectNoEvents()
        }
    }

    @Test
    fun unreachableServerIsRetriedWithGrowingPauses() = runTest {
        val coordinator = coordinator()
        coordinator.signals.test {
            status.value = ConnectivityStatus.ServerUnreachable
            advanceTimeBy(DefaultRefreshCoordinator.RETRY_FIRST_MS + 1)
            assertEquals(RefreshReason.Reconnected, awaitItem().reason)
            advanceTimeBy(DefaultRefreshCoordinator.RETRY_FIRST_MS)
            expectNoEvents()
            advanceTimeBy(DefaultRefreshCoordinator.RETRY_FIRST_MS + 1)
            assertEquals(RefreshReason.Reconnected, awaitItem().reason)

            status.value = ConnectivityStatus.Online
            advanceTimeBy(DefaultRefreshCoordinator.RETRY_MAX_MS * 2)
            expectNoEvents()
        }
    }

    @Test
    fun realtimeEventsBecomeScopedSignals() = runTest(UnconfinedTestDispatcher()) {
        val coordinator = coordinator()
        coordinator.signals.test {
            coordinator.onRealtimeEvent("calendar.changed", """{"from":"2026-12-07","to":"2026-12-09"}""")
            assertEquals(
                RefreshSignal(RefreshReason.Realtime, RefreshScope.Calendar(LocalDate.of(2026, 12, 7), LocalDate.of(2026, 12, 9))),
                awaitItem(),
            )
            coordinator.onRealtimeEvent("calendar.changed", "not json")
            assertEquals(RefreshScope.Calendar(null, null), awaitItem().scope)
            coordinator.onRealtimeEvent("conversation.message", """{"conversation_id":"c1"}""")
            assertEquals(RefreshScope.Conversations, awaitItem().scope)
            coordinator.onRealtimeEvent("turn.status", """{"text":"…"}""")
            coordinator.onPushRefresh()
            assertEquals(RefreshSignal(RefreshReason.Push), awaitItem())
            // The stream opened again after a break: whatever changed in the gap, the open screen reloads it all.
            coordinator.onRealtimeResumed()
            assertEquals(RefreshSignal(RefreshReason.Realtime, RefreshScope.Everything), awaitItem())
        }
    }

    @Test
    fun calendarScopeMatchesOverlappingDates() {
        val changed = RefreshScope.Calendar(LocalDate.of(2026, 12, 7), LocalDate.of(2026, 12, 9))
        assertTrue(changed.affectsCalendar(LocalDate.of(2026, 12, 9), LocalDate.of(2026, 12, 9)))
        assertTrue(changed.affectsCalendar(LocalDate.of(2026, 12, 1), LocalDate.of(2026, 12, 7)))
        assertFalse(changed.affectsCalendar(LocalDate.of(2026, 12, 10), LocalDate.of(2026, 12, 16)))
        assertTrue(RefreshScope.Calendar(null, LocalDate.of(2026, 12, 9)).affectsCalendar(LocalDate.of(2020, 1, 1), LocalDate.of(2020, 1, 1)))
        assertFalse(RefreshScope.Conversations.affectsCalendar(LocalDate.of(2026, 12, 7), LocalDate.of(2026, 12, 7)))
        assertTrue(RefreshScope.Everything.affectsCalendar(LocalDate.of(2026, 12, 7), LocalDate.of(2026, 12, 7)))
    }
}
