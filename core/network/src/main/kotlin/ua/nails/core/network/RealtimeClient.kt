package ua.nails.core.network

import java.io.IOException
import java.time.OffsetDateTime
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.channels.awaitClose
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.callbackFlow
import okhttp3.Dispatcher
import okhttp3.Interceptor
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.Response
import okhttp3.sse.EventSource
import okhttp3.sse.EventSourceListener
import okhttp3.sse.EventSources

/**
 * A subscriber token of the Mercure hub (`POST /realtime/token`, architecture 7.7). One token per connection: the hub
 * closes the stream at a random moment between 80 and 100 % of the token's remaining life, so a reconnection always
 * takes a new one. [subscribeUrl] is the hub with the matchers the token allows, ready to open.
 */
data class RealtimeToken(val token: String, val expiresAt: OffsetDateTime?, val subscribeUrl: String)

/** What the realtime stream brings. */
sealed interface RealtimeEvent {
    /** The hub accepted the subscription: it registers the subscriber before answering, so nothing after is lost. */
    data object Opened : RealtimeEvent

    /** One event: `event:` is [type] (`calendar.changed`…), `data:` is [data] (JSON). */
    data class Message(val type: String, val data: String) : RealtimeEvent
}

/**
 * The stream could not be opened or broke. [status] is the HTTP status of the hub's refusal (401 — the token is not
 * accepted any more: take a new one), null when there was no answer (network, read timeout without heartbeats).
 */
class RealtimeStreamException(val status: Int?, cause: Throwable?) :
    IOException("Realtime stream failed: ${status?.let { "HTTP $it" } ?: cause?.message}", cause)

/** Mercure SSE of the master app (architecture 7.7, 10.2): events of the topics the token allows. */
interface RealtimeClient {
    /**
     * Opens [RealtimeToken.subscribeUrl] (`GET`, `Accept: text/event-stream`) with the token in `Authorization: Bearer`
     * — the hub does not accept it in the query. A cold flow: collecting opens a connection, cancelling closes it.
     * Completes normally when the hub closes the stream (the token expired), fails with [RealtimeStreamException] on a
     * refusal or a broken connection. Heartbeat comments (`:` every 25 s) keep the connection alive and are not emitted.
     */
    fun events(token: RealtimeToken): Flow<RealtimeEvent>
}

/** [httpClient] — [realtimeHttpClient] of the app's client (its connection pool and TLS, not its interceptors). */
internal class OkHttpRealtimeClient(httpClient: OkHttpClient) : RealtimeClient {
    private val factory = EventSources.createFactory(httpClient)

    override fun events(token: RealtimeToken): Flow<RealtimeEvent> = callbackFlow {
        val request = Request.Builder()
            .url(token.subscribeUrl)
            .header(HEADER_AUTHORIZATION, "Bearer ${token.token}")
            .header("Accept", EVENT_STREAM)
            .build()
        val source = factory.newEventSource(
            request,
            object : EventSourceListener() {
                override fun onOpen(eventSource: EventSource, response: Response) {
                    trySend(RealtimeEvent.Opened)
                }

                override fun onEvent(eventSource: EventSource, id: String?, type: String?, data: String) {
                    trySend(RealtimeEvent.Message(type ?: DEFAULT_EVENT_TYPE, data))
                }

                override fun onClosed(eventSource: EventSource) {
                    channel.close()
                }

                override fun onFailure(eventSource: EventSource, t: Throwable?, response: Response?) {
                    channel.close(RealtimeStreamException(response?.code, t))
                }
            },
        )
        awaitClose { source.cancel() }
    }

    internal companion object {
        const val EVENT_STREAM = "text/event-stream"

        /** SSE without an `event:` field (Mercure always sends one for typed updates). */
        const val DEFAULT_EVENT_TYPE = "message"

        /**
         * Longer than two heartbeats (25 s, architecture 7.7): the default 10 s of OkHttp would break every quiet stream,
         * and a dead connection is noticed within a minute.
         */
        const val READ_TIMEOUT_SECONDS = 60L
    }
}

/**
 * The client for the SSE stream: no call timeout (a stream lasts until the token expires), a read timeout longer than
 * the heartbeat, its own dispatcher (a long stream must not take one of the API's per-host slots). The API
 * interceptors are dropped: the token is the hub's, not Sanctum's, `Accept` is `text/event-stream`, and a broken
 * stream says nothing about the API (server status stays with the REST calls).
 */
internal fun realtimeHttpClient(apiClient: OkHttpClient, extraInterceptors: List<Interceptor> = debugInterceptors()): OkHttpClient =
    apiClient.newBuilder()
        .apply {
            interceptors().clear()
            networkInterceptors().clear()
            extraInterceptors.forEach(::addInterceptor)
        }
        .dispatcher(Dispatcher())
        .readTimeout(OkHttpRealtimeClient.READ_TIMEOUT_SECONDS, TimeUnit.SECONDS)
        .callTimeout(0, TimeUnit.SECONDS)
        .build()
