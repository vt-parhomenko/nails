package ua.nails.core.network

import kotlinx.coroutines.flow.toList
import kotlinx.coroutines.test.runTest
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.Headers.Companion.headersOf
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Before
import org.junit.Test

class RealtimeClientTest {
    private lateinit var server: MockWebServer
    private val sanctum = object : AuthTokenProvider {
        override fun currentToken(): String = "1|sanctum-token"

        override fun onUnauthorized(token: String) = fail("the hub's 401 must not end the session")
    }
    private lateinit var apiClient: okhttp3.OkHttpClient
    private lateinit var client: RealtimeClient

    @Before
    fun setUp() {
        server = MockWebServer()
        server.start()
        val config = NetworkConfig(baseUrl = server.url("/").toString(), appVersionCode = 7)
        apiClient = createOkHttpClient(config, sanctum, extraInterceptors = emptyList())
        client = OkHttpRealtimeClient(realtimeHttpClient(apiClient, extraInterceptors = emptyList()))
    }

    @After
    fun tearDown() = server.close()

    private fun token() = RealtimeToken(
        token = "mercure.jwt",
        expiresAt = null,
        subscribeUrl = server.url("/.well-known/mercure?match=https%3A%2F%2Fexample.ua%2Frt%2Ft%2F1%2Fu%2F2&match_urlpattern=https%3A%2F%2Fexample.ua%2Frt%2Ft%2F1%2Fs%2F%3Astaff").toString(),
    )

    @Test
    fun eventsComeWithTheirTypeAndHeartbeatsAreNot() = runTest {
        server.enqueue(
            MockResponse(
                code = 200,
                headers = headersOf("Content-Type", "text/event-stream", "X-Accel-Buffering", "no"),
                body = ":\n\n" +
                    "id: urn:uuid:1\nevent: calendar.changed\ndata: {\"from\":\"2026-12-08\",\"to\":\"2026-12-08\"}\n\n" +
                    ":\n\n" +
                    "event: calendar.changed\ndata: {\"from\":\"2026-12-09\",\"to\":null}\n\n" +
                    "data: {\"x\":1}\n\n",
            ),
        )

        val events = client.events(token()).toList()

        assertEquals(
            listOf(
                RealtimeEvent.Opened,
                RealtimeEvent.Message("calendar.changed", """{"from":"2026-12-08","to":"2026-12-08"}"""),
                RealtimeEvent.Message("calendar.changed", """{"from":"2026-12-09","to":null}"""),
                RealtimeEvent.Message("message", """{"x":1}"""),
            ),
            events,
        )
    }

    @Test
    fun theHubGetsItsOwnTokenAndAsksForAnEventStreamNotTheApi() = runTest {
        server.enqueue(MockResponse(code = 200, headers = headersOf("Content-Type", "text/event-stream"), body = ":\n\n"))

        client.events(token()).toList()

        val request = server.takeRequest()
        assertEquals("GET", request.method)
        assertEquals("/.well-known/mercure", request.url.encodedPath)
        assertEquals("https://example.ua/rt/t/1/u/2", request.url.queryParameter("match"))
        assertEquals("https://example.ua/rt/t/1/s/:staff", request.url.queryParameter("match_urlpattern"))
        assertEquals("the subscriber JWT, not the Sanctum token", "Bearer mercure.jwt", request.headers["Authorization"])
        assertEquals("text/event-stream", request.headers["Accept"])
        assertNull("the API headers are not sent to the hub", request.headers["X-App-Version"])
    }

    @Test
    fun aRefusedTokenFailsWithItsStatus() = runTest {
        server.enqueue(MockResponse(code = 401, headers = headersOf("Content-Type", "text/plain"), body = "Unauthorized"))

        try {
            client.events(token()).toList()
            fail("401 must fail the stream")
        } catch (e: RealtimeStreamException) {
            assertEquals(401, e.status)
        }
    }

    @Test
    fun aStreamOutlivesTheApiTimeoutsAndHeartbeatsFitIntoTheReadTimeout() {
        val http = realtimeHttpClient(apiClient, extraInterceptors = emptyList())

        assertEquals("no call timeout: a stream lasts until the token expires", 0, http.callTimeoutMillis)
        assertTrue("read timeout longer than two 25 s heartbeats", http.readTimeoutMillis > 2 * HEARTBEAT_MS)
        assertTrue("no API interceptors", http.interceptors.isEmpty())
        assertTrue("its own dispatcher, not one of the API's per-host slots", http.dispatcher !== apiClient.dispatcher)
        assertEquals("the same connection pool", apiClient.connectionPool, http.connectionPool)
    }

    private companion object {
        const val HEARTBEAT_MS = 25_000
    }
}
