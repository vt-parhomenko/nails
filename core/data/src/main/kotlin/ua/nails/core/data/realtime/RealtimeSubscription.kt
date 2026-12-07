package ua.nails.core.data.realtime

import androidx.lifecycle.Lifecycle
import java.util.concurrent.atomic.AtomicBoolean
import javax.inject.Inject
import javax.inject.Singleton
import kotlin.math.min
import kotlin.math.roundToLong
import kotlin.coroutines.cancellation.CancellationException
import kotlin.random.Random
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.launch
import ua.nails.core.data.ApplicationScope
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.agent.AgentEvents
import ua.nails.core.data.connectivity.ConnectivityMonitor
import ua.nails.core.data.connectivity.ConnectivityStatus
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.MasterNetworkDataSource
import ua.nails.core.network.RealtimeClient
import ua.nails.core.network.RealtimeEvent
import ua.nails.core.network.RealtimeStreamException

/** What the realtime connection is doing; for tests and diagnostics. */
enum class RealtimeState {
    /** Not wanted now: signed out, the app in the background or no network. */
    Idle,

    /** Taking a token and opening the stream. */
    Connecting,
    Connected,

    /** A pause before the next attempt after a failure. */
    Waiting,

    /**
     * The server refused the token for good (403 `tenant_suspended`/`forbidden`, 426, 401): no more attempts until the
     * next sign-in or return to the foreground.
     */
    Stopped,
}

/**
 * Keeps the Mercure stream open while it is useful (plan 1.4.7, architecture 7.7, 10.7): signed in, the app in the
 * foreground (`ProcessLifecycleOwner`, as `DefaultRefreshCoordinator`) and the device has a network. In the background
 * there is no stream; returning to the foreground reloads the screen anyway.
 *
 * - Every connection takes a new token (`POST /realtime/token`): the hub closes the stream at 80–100 % of the token's
 *   remaining life, and then a new one is taken at once.
 * - 401 of the hub — a new token right away (once; then with pauses). 403 of the token endpoint (`tenant_suspended`,
 *   `forbidden`), 426 and 401 stop the attempts: the rest of the app already shows why.
 * - Failures — pauses of 1, 2, 4… up to 60 s with ±20 % jitter, reset by a connection that lived a minute.
 * - Events go to [RefreshCoordinator.onRealtimeEvent] and to [AgentEvents] (the assistant's `turn.*`, `plan.*`, plan
 *   1.6.2). The hub keeps no history, so a stream that opens again after a
 *   break calls [RefreshCoordinator.onRealtimeResumed] and the open screen reloads; the first stream after the start or
 *   the foreground does not (the screens load on their own then).
 */
@Singleton
internal class RealtimeSubscription(
    private val sessions: SessionRepository,
    private val connectivity: ConnectivityMonitor,
    private val network: MasterNetworkDataSource,
    private val client: RealtimeClient,
    private val refreshes: RefreshCoordinator,
    private val agentEvents: AgentEvents,
    private val scope: CoroutineScope,
    private val now: () -> Long,
    private val jitter: () -> Double,
) {
    @Inject
    constructor(
        sessions: SessionRepository,
        connectivity: ConnectivityMonitor,
        network: MasterNetworkDataSource,
        client: RealtimeClient,
        refreshes: RefreshCoordinator,
        agentEvents: AgentEvents,
        @ApplicationScope scope: CoroutineScope,
    ) : this(
        sessions, connectivity, network, client, refreshes, agentEvents, scope,
        now = { System.nanoTime() / NANOS_IN_MILLI },
        jitter = { Random.nextDouble(1 - JITTER, 1 + JITTER) },
    )

    private val _state = MutableStateFlow(RealtimeState.Idle)
    val state: StateFlow<RealtimeState> = _state.asStateFlow()

    private val started = AtomicBoolean(false)

    /** Called once on the main thread with the process lifecycle; does nothing the second time. */
    fun start(processLifecycle: Lifecycle) =
        start(processLifecycle.currentStateFlow.map { it.isAtLeast(Lifecycle.State.STARTED) })

    fun start(foreground: Flow<Boolean>) {
        if (!started.compareAndSet(false, true)) return
        scope.launch {
            combine(
                sessions.session.map { it?.key }.distinctUntilChanged(),
                foreground.distinctUntilChanged(),
                connectivity.status.map { it != ConnectivityStatus.NoNetwork }.distinctUntilChanged(),
            ) { sessionKey, isForeground, hasNetwork -> sessionKey.takeIf { isForeground && hasNetwork } }
                .distinctUntilChanged()
                .collectLatest { sessionKey ->
                    if (sessionKey == null) _state.value = RealtimeState.Idle else stayConnected()
                }
        }
    }

    /** Runs until cancelled (signed out, background, no network) or until the server refuses for good. */
    private suspend fun stayConnected() {
        var failures = 0
        var hubRefusals = 0
        var connectedBefore = false
        while (true) {
            _state.value = RealtimeState.Connecting
            val token = when (val result = network.realtimeToken()) {
                is ApiResult.Success -> result.value
                is ApiResult.Failure -> {
                    if (result.error.stopsRealtime()) {
                        _state.value = RealtimeState.Stopped
                        return
                    }
                    pause(failures++)
                    continue
                }
            }
            var openedAt: Long? = null
            val outcome = try {
                client.events(token).collect { event ->
                    when (event) {
                        RealtimeEvent.Opened -> {
                            openedAt = now()
                            hubRefusals = 0
                            _state.value = RealtimeState.Connected
                            if (connectedBefore) refreshes.onRealtimeResumed()
                            connectedBefore = true
                        }
                        is RealtimeEvent.Message -> {
                            refreshes.onRealtimeEvent(event.type, event.data)
                            agentEvents.onRealtimeEvent(event.type, event.data)
                        }
                    }
                }
                null
            } catch (e: CancellationException) {
                throw e
            } catch (e: Exception) {
                // Anything else (a malformed address from the server…) is a failure too, never a crash of the app.
                e
            }
            val lived = openedAt?.let { now() - it } ?: 0L
            if (lived >= HEALTHY_CONNECTION_MS) failures = 0
            when {
                // The hub closed a stream that lived long enough: the token expired, take a new one at once.
                outcome == null && lived >= HEALTHY_CONNECTION_MS -> Unit
                // The hub no longer accepts the token (expired meanwhile, keys rotated): a new one, at once the first time.
                (outcome as? RealtimeStreamException)?.status == HTTP_UNAUTHORIZED && hubRefusals++ == 0 -> Unit
                else -> pause(failures++)
            }
        }
    }

    private suspend fun pause(failures: Int) {
        _state.value = RealtimeState.Waiting
        delay(backoffMs(failures, jitter()))
    }

    private fun ApiError.stopsRealtime(): Boolean = when (this) {
        is ApiError.Unauthorized, is ApiError.UpdateRequired -> true
        is ApiError.Http -> status == HTTP_FORBIDDEN
        is ApiError.Network, is ApiError.RateLimited, is ApiError.Unexpected -> false
    }

    internal companion object {
        const val FIRST_PAUSE_MS = 1_000L
        const val MAX_PAUSE_MS = 60_000L
        const val JITTER = 0.2

        /** A connection that lived this long was healthy: its end resets the pauses. */
        const val HEALTHY_CONNECTION_MS = 60_000L

        private const val HTTP_UNAUTHORIZED = 401
        private const val HTTP_FORBIDDEN = 403
        private const val NANOS_IN_MILLI = 1_000_000L
        private const val MAX_DOUBLINGS = 16

        /** 1, 2, 4… s up to [MAX_PAUSE_MS], multiplied by [factor] (the jitter). */
        fun backoffMs(failures: Int, factor: Double = 1.0): Long {
            val base = min(MAX_PAUSE_MS, FIRST_PAUSE_MS shl failures.coerceIn(0, MAX_DOUBLINGS))
            return (base * factor).roundToLong()
        }
    }
}
