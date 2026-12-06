package ua.nails.core.data.refresh

import androidx.lifecycle.DefaultLifecycleObserver
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleOwner
import androidx.lifecycle.ProcessLifecycleOwner
import java.time.LocalDate
import java.time.format.DateTimeParseException
import java.util.concurrent.atomic.AtomicBoolean
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.channels.BufferOverflow
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.SharedFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.launch
import kotlinx.serialization.SerializationException
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull
import ua.nails.core.data.ApplicationScope
import ua.nails.core.data.connectivity.ConnectivityMonitor
import ua.nails.core.data.connectivity.ConnectivityStatus

@Singleton
internal class DefaultRefreshCoordinator @Inject constructor(
    private val connectivity: ConnectivityMonitor,
    @ApplicationScope private val scope: CoroutineScope,
) : RefreshCoordinator, DataLayerStartup {

    private val _signals = MutableSharedFlow<RefreshSignal>(
        extraBufferCapacity = SIGNAL_BUFFER,
        onBufferOverflow = BufferOverflow.DROP_OLDEST,
    )
    override val signals: SharedFlow<RefreshSignal> = _signals.asSharedFlow()

    private val started = AtomicBoolean(false)

    /** Must be called on the main thread (ProcessLifecycleOwner); does nothing the second time. */
    override fun start() = start(ProcessLifecycleOwner.get().lifecycle)

    fun start(processLifecycle: Lifecycle) {
        if (!started.compareAndSet(false, true)) return
        processLifecycle.addObserver(
            object : DefaultLifecycleObserver {
                private var firstStart = true

                override fun onStart(owner: LifecycleOwner) {
                    // The cold start is not a "return": screens load on their own.
                    if (firstStart) firstStart = false else onAppForeground()
                }
            },
        )
        scope.launch {
            var previous = connectivity.status.value
            connectivity.status.collect { status ->
                if (previous == ConnectivityStatus.NoNetwork && status != ConnectivityStatus.NoNetwork) {
                    emit(RefreshReason.Reconnected)
                }
                previous = status
            }
        }
        scope.launch {
            // While the server cannot be reached, nudge the open screen to try again with a growing pause.
            connectivity.status.collectLatest { status ->
                if (status != ConnectivityStatus.ServerUnreachable) return@collectLatest
                var pause = RETRY_FIRST_MS
                while (true) {
                    delay(pause)
                    emit(RefreshReason.Reconnected)
                    pause = (pause * 2).coerceAtMost(RETRY_MAX_MS)
                }
            }
        }
    }

    fun onAppForeground() = emit(RefreshReason.Foreground)

    override fun onRealtimeEvent(type: String, data: String?) {
        val changed = when (type) {
            "calendar.changed" -> data.jsonObject().let { RefreshScope.Calendar(it.date("from"), it.date("to")) }
            "conversation.message" -> RefreshScope.Conversations
            "notification.created" -> RefreshScope.Notifications
            else -> return
        }
        _signals.tryEmit(RefreshSignal(RefreshReason.Realtime, changed))
    }

    override fun onPushRefresh() = emit(RefreshReason.Push)

    private fun emit(reason: RefreshReason) {
        _signals.tryEmit(RefreshSignal(reason))
    }

    private fun String?.jsonObject(): JsonObject? = this?.let {
        try {
            json.parseToJsonElement(it) as? JsonObject
        } catch (_: SerializationException) {
            null
        }
    }

    /** A missing or unreadable bound widens the range: better one extra reload than a stale screen. */
    private fun JsonObject?.date(key: String): LocalDate? {
        val text = (this?.get(key) as? JsonPrimitive)?.contentOrNull ?: return null
        return try {
            LocalDate.parse(text)
        } catch (_: DateTimeParseException) {
            null
        }
    }

    internal companion object {
        const val SIGNAL_BUFFER = 8
        const val RETRY_FIRST_MS = 15_000L
        const val RETRY_MAX_MS = 120_000L
        private val json = Json { ignoreUnknownKeys = true }
    }
}
