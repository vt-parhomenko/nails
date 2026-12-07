package ua.nails.core.data.agent

import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.channels.BufferOverflow
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.SharedFlow
import kotlinx.coroutines.flow.asSharedFlow
import ua.nails.core.model.AgentEvent
import ua.nails.core.network.AgentEventParser

/**
 * The assistant's events from the realtime stream (plan 1.6.2, architecture 7.7): `RealtimeSubscription` hands every
 * event here, the agent ones (`turn.*`, `plan.*`) come out as [AgentEvent] for [AgentRepository]. Hot, without replay:
 * what came while nobody listened is read again from GET /agent/turns/{id}.
 */
@Singleton
class AgentEvents @Inject constructor() {
    private val _events = MutableSharedFlow<AgentEvent>(extraBufferCapacity = BUFFER, onBufferOverflow = BufferOverflow.DROP_OLDEST)
    val events: SharedFlow<AgentEvent> = _events.asSharedFlow()

    fun onRealtimeEvent(type: String, data: String?) {
        AgentEventParser.parse(type, data)?.let(_events::tryEmit)
    }

    private companion object {
        /** A turn gives a dozen events within a second; a slow collector loses the oldest, GET fills the gap. */
        const val BUFFER = 64
    }
}
