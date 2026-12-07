package ua.nails.core.data.realtime

import java.time.ZoneId
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.async
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.emitAll
import kotlinx.coroutines.flow.emptyFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.flow
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.UnusedNetwork
import ua.nails.core.data.agent.AgentEvents
import ua.nails.core.data.connectivity.ConnectivityMonitor
import ua.nails.core.data.connectivity.ConnectivityStatus
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.data.refresh.RefreshSignal
import ua.nails.core.model.AgentEvent
import ua.nails.core.model.Session
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.Problem
import ua.nails.core.network.RealtimeClient
import ua.nails.core.network.RealtimeEvent
import ua.nails.core.network.RealtimeStreamException
import ua.nails.core.network.RealtimeToken

@OptIn(ExperimentalCoroutinesApi::class)
class RealtimeSubscriptionTest {
    private val session = MutableStateFlow<Session?>(Session("Олена", "Демо", ZoneId.of("Europe/Kyiv"), key = "sign-in-1"))
    private val foreground = MutableStateFlow(true)
    private val status = MutableStateFlow(ConnectivityStatus.Online)
    private val sessions = object : SessionRepository {
        override val session: Flow<Session?> = this@RealtimeSubscriptionTest.session
        override suspend fun login(phone: String, code: String) = error("not used")
        override suspend fun refreshProfile() = ApiResult.Success(Unit)
        override suspend fun logout() = Unit
    }
    private val connectivity = object : ConnectivityMonitor {
        override val status = this@RealtimeSubscriptionTest.status
    }
    private val network = TokenServer()
    private val hub = FakeHub()
    private val refreshes = RecordingRefreshes()
    private val agentEvents = AgentEvents()

    private fun TestScope.subscription() = RealtimeSubscription(
        sessions, connectivity, network, hub, refreshes, agentEvents, backgroundScope,
        now = { testScheduler.currentTime },
        jitter = { 1.0 },
    ).also {
        it.start(foreground)
        runCurrent()
    }

    @Test
    fun streamIsOpenOnlyWhileSignedInInTheForegroundWithANetwork() = runTest {
        foreground.value = false
        session.value = null
        val subscription = subscription()
        assertEquals(0, network.calls)

        session.value = Session(null, null, ZoneId.of("Europe/Kyiv"), key = "sign-in-2")
        runCurrent()
        assertEquals("not in the background", 0, network.calls)

        foreground.value = true
        runCurrent()
        assertEquals(1, network.calls)
        hub.last.open()
        runCurrent()
        assertEquals(RealtimeState.Connected, subscription.state.value)
        assertEquals("Bearer of the hub: the token just taken", "t1", hub.last.token.token)

        status.value = ConnectivityStatus.NoNetwork
        runCurrent()
        assertTrue("no network — no stream", hub.last.cancelled)
        assertEquals(RealtimeState.Idle, subscription.state.value)

        status.value = ConnectivityStatus.Online
        runCurrent()
        assertEquals("a new token for the new stream", "t2", hub.last.token.token)

        foreground.value = false
        runCurrent()
        assertTrue("background — no stream", hub.last.cancelled)

        foreground.value = true
        runCurrent()
        session.value = null
        runCurrent()
        assertTrue("signed out — no stream", hub.last.cancelled)
        assertEquals(3, network.calls)
        assertEquals(RealtimeState.Idle, subscription.state.value)
    }

    @Test
    fun eventsGoToTheRefreshCoordinatorAndAReconnectionReloadsTheScreen() = runTest {
        subscription()
        hub.last.open()
        hub.last.send(RealtimeEvent.Message("calendar.changed", """{"from":"2026-12-08","to":null}"""))
        runCurrent()
        assertEquals(listOf("calendar.changed" to """{"from":"2026-12-08","to":null}"""), refreshes.events)
        // The assistant's events go to the agent layer (plan 1.6.2).
        val agent = backgroundScope.async { agentEvents.events.first() }
        runCurrent()
        hub.last.send(RealtimeEvent.Message("turn.status", """{"turn_id":"t1","text":"Думаю…"}"""))
        runCurrent()
        assertEquals(AgentEvent.Status("t1", "Думаю…"), agent.await())
        assertEquals("the first stream does not reload: screens load on their own", 0, refreshes.resumes)

        // The hub closes the stream when the token runs out: a new token and a new stream at once.
        advanceTimeBy(50 * MINUTE_MS)
        hub.last.close()
        runCurrent()
        assertEquals(2, network.calls)
        assertEquals("t2", hub.last.token.token)
        hub.last.open()
        runCurrent()
        assertEquals("events of the gap are lost: the open screen reloads", 1, refreshes.resumes)
    }

    @Test
    fun aRefusedTokenIsReplacedAtOnceThenWithPauses() = runTest {
        val subscription = subscription()
        hub.last.fail(401)
        runCurrent()
        assertEquals("a new token at once", 2, network.calls)

        hub.last.fail(401)
        runCurrent()
        assertEquals(RealtimeState.Waiting, subscription.state.value)
        advanceTimeBy(RealtimeSubscription.FIRST_PAUSE_MS - 1)
        runCurrent()
        assertEquals("the second refusal in a row waits", 2, network.calls)
        advanceTimeBy(2)
        runCurrent()
        assertEquals(3, network.calls)
    }

    @Test
    fun failuresWaitLongerAndLongerAndAHealthyStreamResetsThePause() = runTest {
        network.failures += List(3) { ApiResult.Failure(ApiError.Network(java.io.IOException("down"))) }
        subscription()
        assertEquals(1, network.calls)
        advanceTimeBy(1_001)
        runCurrent()
        assertEquals("after 1 s", 2, network.calls)
        advanceTimeBy(1_998)
        runCurrent()
        assertEquals(2, network.calls)
        advanceTimeBy(2)
        runCurrent()
        assertEquals("after 2 s more", 3, network.calls)
        advanceTimeBy(4_001)
        runCurrent()
        assertEquals("after 4 s more", 4, network.calls)

        // A stream that breaks right after opening does not spin: the pauses keep growing.
        hub.last.open()
        hub.last.fail(null)
        runCurrent()
        advanceTimeBy(8_001)
        runCurrent()
        assertEquals(5, network.calls)

        // One that lived long enough resets them.
        hub.last.open()
        runCurrent()
        advanceTimeBy(2 * MINUTE_MS)
        hub.last.fail(null)
        runCurrent()
        advanceTimeBy(RealtimeSubscription.FIRST_PAUSE_MS + 1)
        runCurrent()
        assertEquals(6, network.calls)
    }

    @Test
    fun aSuspendedTenantStopsTheAttemptsUntilTheAppComesBack() = runTest {
        network.failures += ApiResult.Failure(ApiError.Http(403, Problem(403, "tenant_suspended", "Кабінет призупинено", null)))
        val subscription = subscription()
        assertEquals(RealtimeState.Stopped, subscription.state.value)
        advanceTimeBy(10 * MINUTE_MS)
        runCurrent()
        assertEquals(1, network.calls)

        foreground.value = false
        runCurrent()
        foreground.value = true
        runCurrent()
        assertEquals("back to the foreground — another try", 2, network.calls)
        assertFalse(hub.last.cancelled)
    }

    @Test
    fun anUnexpectedFailureIsAPauseNotACrash() = runTest {
        hub.throwOnNext = IllegalArgumentException("bad url")
        val subscription = subscription()
        assertEquals(RealtimeState.Waiting, subscription.state.value)
        advanceTimeBy(RealtimeSubscription.FIRST_PAUSE_MS + 1)
        runCurrent()
        assertEquals(2, network.calls)
    }

    @Test
    fun pausesGrowUpToAMinute() {
        assertEquals(1_000L, RealtimeSubscription.backoffMs(0))
        assertEquals(2_000L, RealtimeSubscription.backoffMs(1))
        assertEquals(32_000L, RealtimeSubscription.backoffMs(5))
        assertEquals(60_000L, RealtimeSubscription.backoffMs(6))
        assertEquals(60_000L, RealtimeSubscription.backoffMs(1_000))
        assertEquals(1_200L, RealtimeSubscription.backoffMs(0, 1.2))
    }

    /** POST /realtime/token: [failures] first, then t1, t2… */
    private class TokenServer : UnusedNetwork() {
        val failures = ArrayDeque<ApiResult.Failure>()
        var calls = 0
        private var issued = 0

        override suspend fun realtimeToken(): ApiResult<RealtimeToken> {
            calls++
            failures.removeFirstOrNull()?.let { return it }
            issued++
            return ApiResult.Success(RealtimeToken("t$issued", null, "https://api.example.ua/.well-known/mercure?match=x"))
        }
    }

    private class FakeHub : RealtimeClient {
        val connections = mutableListOf<Connection>()
        val last: Connection get() = connections.last()
        var throwOnNext: Exception? = null

        override fun events(token: RealtimeToken): Flow<RealtimeEvent> {
            throwOnNext?.let {
                throwOnNext = null
                return flow { throw it }
            }
            val connection = Connection(token)
            connections += connection
            return flow {
                try {
                    emitAll(connection.channel)
                } finally {
                    connection.cancelled = !connection.closedByHub
                }
            }
        }
    }

    private class Connection(val token: RealtimeToken) {
        val channel = Channel<RealtimeEvent>(Channel.UNLIMITED)

        /** The subscriber closed the stream (background, sign-out, no network), not the hub. */
        var cancelled = false
        var closedByHub = false

        fun open() = send(RealtimeEvent.Opened)

        fun send(event: RealtimeEvent) {
            channel.trySend(event)
        }

        fun close() {
            closedByHub = true
            channel.close()
        }

        fun fail(status: Int?) {
            closedByHub = true
            channel.close(RealtimeStreamException(status, null))
        }
    }

    private class RecordingRefreshes : RefreshCoordinator {
        val events = mutableListOf<Pair<String, String?>>()
        var resumes = 0
        override val signals: Flow<RefreshSignal> = emptyFlow()

        override fun onRealtimeEvent(type: String, data: String?) {
            events += type to data
        }

        override fun onRealtimeResumed() {
            resumes++
        }

        override fun onPushRefresh() = Unit
    }

    private companion object {
        const val MINUTE_MS = 60_000L
    }
}
