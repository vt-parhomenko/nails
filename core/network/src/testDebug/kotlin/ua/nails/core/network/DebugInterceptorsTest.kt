package ua.nails.core.network

import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.Request
import org.junit.After
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * The debug build's HTTP log (logcat) masks the client search, page cursors and tokens (acceptance of 1.4: the debug
 * build on the customer's phone wrote `GET /api/v1/clients?q=<name or phone>` in full). Only the debug variant has it.
 */
class DebugInterceptorsTest {
    private lateinit var server: MockWebServer
    private val lines = mutableListOf<String>()

    @Before
    fun setUp() {
        server = MockWebServer()
        server.start()
    }

    @After
    fun tearDown() = server.close()

    @Test
    fun theLogMasksTheSearchCursorAndTokenButKeepsTheRestOfTheLine() {
        server.enqueue(MockResponse(code = 200, body = "{\"data\":[]}"))
        val tokens = object : AuthTokenProvider {
            override fun currentToken(): String = "1|secret-sanctum-token"

            override fun onUnauthorized(token: String) = Unit
        }
        val client = createOkHttpClient(
            NetworkConfig(baseUrl = server.url("/").toString(), appVersionCode = 7),
            tokens,
            extraInterceptors = debugInterceptors { lines += it },
        )
        val url = server.url("/api/v1/clients").newBuilder()
            .addQueryParameter("q", "Олена 0671234567")
            .addQueryParameter("cursor", "eyJkaXNwbGF5X25hbWUiOiLQntC70LXQvdCwIn0")
            .addQueryParameter("per_page", "50")
            .addQueryParameter("authorization", "mercure.jwt")
            .build()

        client.newCall(Request.Builder().url(url).build()).execute().use { assertTrue(it.isSuccessful) }

        val log = lines.joinToString("\n")
        val requestLine = lines.first { it.startsWith("--> GET") }
        val responseLine = lines.first { it.startsWith("<-- 200") }
        for (line in listOf(requestLine, responseLine)) {
            assertTrue(line, line.contains("/api/v1/clients?q="))
            assertTrue(line, line.contains("per_page=50"))
        }
        for (secret in listOf("Олена", "%D0%9E", "0671234567", "eyJkaXNwbGF5X25hbWUi", "mercure.jwt", "secret-sanctum-token")) {
            assertFalse("$secret leaked into the log:\n$log", log.contains(secret))
        }
        // The request really carried them: only the log is masked.
        val recorded = server.takeRequest()
        assertTrue(recorded.url.queryParameter("q") == "Олена 0671234567")
    }
}
