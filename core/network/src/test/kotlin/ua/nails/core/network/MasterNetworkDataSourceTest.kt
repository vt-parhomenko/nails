package ua.nails.core.network

import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.Headers.Companion.headersOf
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Money
import ua.nails.core.model.TenantMode

class MasterNetworkDataSourceTest {
    private lateinit var server: MockWebServer
    private val tokens = FakeTokens()
    private lateinit var source: MasterNetworkDataSource

    @Before
    fun setUp() {
        server = MockWebServer()
        server.start()
        source = sourceFor(server.url("/").toString())
    }

    @After
    fun tearDown() = server.close()

    private fun sourceFor(baseUrl: String): MasterNetworkDataSource {
        val config = NetworkConfig(baseUrl = baseUrl, appVersionCode = 42)
        val client = createOkHttpClient(config, tokens, extraInterceptors = emptyList())
        return RetrofitMasterNetworkDataSource(createMasterApi(config, client), NetworkJson)
    }

    private fun json(code: Int, body: String, vararg headers: String) = MockResponse(
        code = code,
        headers = headersOf("Content-Type", "application/json", *headers),
        body = body,
    )

    private fun problem(code: Int, body: String, vararg headers: String) = MockResponse(
        code = code,
        headers = headersOf("Content-Type", "application/problem+json", *headers),
        body = body,
    )

    @Test
    fun issueTokenPostsJsonWithAppVersionAndParsesWrappedResponse() = runTest {
        server.enqueue(json(201, """{"data":{"token":"1|abc","expires_at":"2027-03-06T12:00:00+02:00"}}"""))

        val result = source.issueToken("+380671234567", "123456", "device-1", "Google Pixel 8")

        val token = (result as ApiResult.Success).value
        assertEquals("1|abc", token.token)
        assertEquals(OffsetDateTime.parse("2027-03-06T12:00:00+02:00"), token.expiresAt)
        val request = server.takeRequest()
        assertEquals("POST", request.method)
        assertEquals("/api/v1/auth/token", request.url.encodedPath)
        assertEquals("42", request.headers[HEADER_APP_VERSION])
        assertEquals("application/json", request.headers["Accept"])
        assertNull("no token before login", request.headers[HEADER_AUTHORIZATION])
        val body = Json.parseToJsonElement(request.body!!.utf8()).jsonObject
        assertEquals("+380671234567", body["phone"]!!.jsonPrimitive.content)
        assertEquals("123456", body["code"]!!.jsonPrimitive.content)
        assertEquals("device-1", body["device_id"]!!.jsonPrimitive.content)
        assertEquals("Google Pixel 8", body["device_name"]!!.jsonPrimitive.content)
        assertTrue("tenant_id is omitted when null", "tenant_id" !in body)
    }

    @Test
    fun issueTokenAcceptsUnwrappedResponse() = runTest {
        server.enqueue(json(200, """{"token":"2|xyz","expires_at":null,"unknown_field":true}"""))

        val token = (source.issueToken("+380671234567", "123456", "d", "n") as ApiResult.Success).value

        assertEquals("2|xyz", token.token)
        assertNull(token.expiresAt)
    }

    @Test
    fun meSendsBearerTokenAndMapsProfile() = runTest {
        tokens.token = "1|abc"
        server.enqueue(
            json(
                200,
                """
                {"data":{
                  "user":{"id":"u1","name":"Олена","phone":"+380671234567"},
                  "tenant":{"id":"t1","name":"Студія","slug":"olena","mode":"studio","timezone":"Europe/Kyiv"},
                  "role":"owner",
                  "staff":[{"id":"s1","display_name":"Олена"},{"id":"s2","display_name":"Ірина"}]
                }}
                """.trimIndent(),
            ),
        )

        val me = (source.me() as ApiResult.Success).value

        assertEquals("Bearer 1|abc", server.takeRequest().headers[HEADER_AUTHORIZATION])
        assertEquals("Олена", me.userName)
        assertEquals(TenantMode.Studio, me.tenantMode)
        assertEquals(MembershipRole.Owner, me.role)
        assertEquals(ZoneId.of("Europe/Kyiv"), me.timeZone)
        assertEquals(listOf("Олена", "Ірина"), me.staff.map { it.displayName })
    }

    @Test
    fun appointmentsSendDateRangeFollowCursorAndMapFields() = runTest {
        tokens.token = "1|abc"
        server.enqueue(
            json(
                200,
                """
                {"data":[{
                  "id":"a2","status":"pending",
                  "starts_at":"2026-12-07T13:00:00+02:00","ends_at":"2026-12-07T14:00:00+02:00",
                  "client":null,"client_name_snapshot":"Ірина",
                  "items":[{"name":"Педикюр","kind":"main","duration_min":60,"price_amount":50000}],
                  "total_price_amount":50000,"currency":"UAH"
                }],
                "meta":{"next_cursor":"c2","per_page":1}}
                """.trimIndent(),
            ),
        )
        server.enqueue(
            json(
                200,
                """
                {"data":[{
                  "id":10,"status":"brand_new_status",
                  "starts_at":"2026-12-07T08:00:00Z","ends_at":"2026-12-07T09:30:00Z",
                  "client":{"id":"c1","display_name":"Олена","phone":"+380671234567"},
                  "items":[{"name":"Манікюр"},{"name":" "}],
                  "client_comment":"  "
                }],
                "meta":{"next_cursor":null}}
                """.trimIndent(),
            ),
        )

        val list = (source.appointments(LocalDate.of(2026, 12, 7), LocalDate.of(2026, 12, 7)) as ApiResult.Success).value

        val first = server.takeRequest()
        assertEquals("/api/v1/appointments", first.url.encodedPath)
        assertEquals("2026-12-07", first.url.queryParameter("from"))
        assertEquals("2026-12-07", first.url.queryParameter("to"))
        assertNull(first.url.queryParameter("cursor"))
        assertEquals("c2", server.takeRequest().url.queryParameter("cursor"))

        assertEquals("sorted by start", listOf("10", "a2"), list.map { it.id })
        val olena = list[0]
        assertEquals(AppointmentStatus.Unknown, olena.status)
        assertEquals("Олена", olena.clientName)
        assertEquals(listOf("Манікюр"), olena.services)
        assertNull(olena.totalPrice)
        assertNull(olena.clientComment)
        val iryna = list[1]
        assertEquals(AppointmentStatus.Pending, iryna.status)
        assertEquals("Ірина", iryna.clientName)
        assertEquals(Money(50_000, "UAH"), iryna.totalPrice)
    }

    @Test
    fun validationProblemKeepsCodeAndFieldErrors() = runTest {
        server.enqueue(
            problem(
                422,
                """{"type":"about:blank","title":"Неправильний код","status":422,"code":"validation_failed",
                   "errors":{"code":["Код недійсний"],"phone":"Невірний номер"}}""",
            ),
        )

        val error = (source.issueToken("+380671234567", "000000", "d", "n") as ApiResult.Failure).error

        error as ApiError.Http
        assertEquals(422, error.status)
        val problem = error.problem!!
        assertEquals("validation_failed", problem.code)
        assertEquals(listOf("Код недійсний"), problem.fieldErrors["code"])
        assertEquals(listOf("Невірний номер"), problem.fieldErrors["phone"])
    }

    @Test
    fun unauthorizedEndsTheSessionOfThatToken() = runTest {
        tokens.token = "1|expired"
        server.enqueue(problem(401, """{"title":"Unauthenticated.","status":401}"""))

        val error = (source.me() as ApiResult.Failure).error

        assertTrue(error is ApiError.Unauthorized)
        assertEquals(listOf("1|expired"), tokens.unauthorized)
    }

    @Test
    fun unauthorizedWithoutTokenDoesNotTouchSession() = runTest {
        server.enqueue(problem(401, """{"title":"Unauthenticated.","status":401}"""))

        assertTrue((source.me() as ApiResult.Failure).error is ApiError.Unauthorized)
        assertTrue(tokens.unauthorized.isEmpty())
    }

    @Test
    fun upgradeRequiredByStatusOrCode() = runTest {
        server.enqueue(problem(426, """{"title":"Upgrade Required","status":426,"code":"app_update_required"}"""))
        server.enqueue(problem(400, """{"status":400,"code":"app_update_required"}"""))

        assertTrue((source.me() as ApiResult.Failure).error is ApiError.UpdateRequired)
        assertTrue((source.me() as ApiResult.Failure).error is ApiError.UpdateRequired)
    }

    @Test
    fun rateLimitReadsRetryAfter() = runTest {
        server.enqueue(problem(429, """{"title":"Too Many Attempts.","status":429}""", "Retry-After", "60"))

        val error = (source.issueToken("+380671234567", "123456", "d", "n") as ApiResult.Failure).error

        assertEquals(60L, (error as ApiError.RateLimited).retryAfterSeconds)
    }

    @Test
    fun htmlErrorPageGivesHttpErrorWithoutProblem() = runTest {
        server.enqueue(MockResponse(code = 502, headers = headersOf("Content-Type", "text/html"), body = "<html>Bad gateway</html>"))

        val error = (source.me() as ApiResult.Failure).error

        assertEquals(502, (error as ApiError.Http).status)
        assertNull(error.problem)
    }

    @Test
    fun malformedJsonGivesUnexpected() = runTest {
        server.enqueue(json(200, """{"data":{"user":"""))
        server.enqueue(json(200, """{"data":[{"id":"x","starts_at":"not a date","ends_at":"2026-12-07T09:30:00Z"}]}"""))

        assertTrue((source.me() as ApiResult.Failure).error is ApiError.Unexpected)
        val range = LocalDate.of(2026, 12, 7)
        assertTrue((source.appointments(range, range) as ApiResult.Failure).error is ApiError.Unexpected)
    }

    @Test
    fun repeatedCursorIsRejectedInsteadOfLoopingForever() = runTest {
        repeat(2) { server.enqueue(json(200, """{"data":[],"meta":{"next_cursor":"same"}}""")) }
        val range = LocalDate.of(2026, 12, 7)

        assertTrue((source.appointments(range, range) as ApiResult.Failure).error is ApiError.Unexpected)
    }

    @Test
    fun logoutAcceptsNoContent() = runTest {
        tokens.token = "1|abc"
        server.enqueue(MockResponse(code = 204))

        assertEquals(ApiResult.Success(Unit), source.logout())
        val request = server.takeRequest()
        assertEquals("/api/v1/auth/logout", request.url.encodedPath)
        assertEquals("Bearer 1|abc", request.headers[HEADER_AUTHORIZATION])
    }

    @Test
    fun connectionFailureGivesNetworkError() = runTest {
        val url = server.url("/").toString()
        server.close()

        val error = (sourceFor(url).me() as ApiResult.Failure).error

        assertTrue(error.toString(), error is ApiError.Network)
    }

    private class FakeTokens : AuthTokenProvider {
        @Volatile var token: String? = null
        val unauthorized = mutableListOf<String>()

        override fun currentToken(): String? = token

        override fun onUnauthorized(token: String) {
            unauthorized += token
        }
    }
}
