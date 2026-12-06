package ua.nails.core.network

import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import kotlinx.coroutines.test.runTest
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.Headers.Companion.headersOf
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Before
import org.junit.Test
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Money
import ua.nails.core.model.TenantMode

/**
 * Replays responses of the server through the whole network stack. Fixtures live in `src/test/resources/server-v0`;
 * where each one comes from (recorded from the dev server or built from the server's own tests) is listed in the
 * README.md next to them. Re-record them when the server contract changes (architecture 7.12–7.15,
 * `openapi/openapi.json` of the server; `docs/api-contract-v0.md`).
 */
class ServerContractV0Test {
    private lateinit var server: MockWebServer
    private val tokens = Tokens()
    private val status = DefaultServerStatus()
    private lateinit var source: MasterNetworkDataSource

    @Before
    fun setUp() {
        server = MockWebServer()
        server.start()
        val config = NetworkConfig(baseUrl = server.url("/").toString(), appVersionCode = 1)
        source = RetrofitMasterNetworkDataSource(
            createMasterApi(config, createOkHttpClient(config, tokens, extraInterceptors = emptyList(), serverStatus = status)),
            NetworkJson,
        )
    }

    @After
    fun tearDown() = server.close()

    private fun fixture(name: String): String =
        requireNotNull(javaClass.getResource("/server-v0/$name")) { "No fixture $name" }.readText()

    private fun reply(code: Int, name: String, contentType: String = "application/json", vararg headers: String) =
        server.enqueue(
            MockResponse(code = code, headers = headersOf("Content-Type", contentType, *headers), body = fixture(name)),
        )

    @Test
    fun calendarDaysWithDayOffIntervalsAndAppointmentAreRead() = runTest {
        tokens.token = "t"
        reply(200, "calendar_200.json")

        val calendar = (source.calendar(LocalDate.of(2026, 12, 6), LocalDate.of(2026, 12, 7)) as ApiResult.Success).value

        val request = server.takeRequest()
        assertEquals("/api/v1/calendar", request.url.encodedPath)
        assertEquals("2026-12-06", request.url.queryParameter("from"))
        assertEquals("2026-12-07", request.url.queryParameter("to"))
        assertEquals(ZoneId.of("Europe/Kyiv"), calendar.timeZone)
        assertEquals(0L, calendar.calendarVersion)
        val (sunday, monday) = calendar.days
        assertEquals(LocalDate.of(2026, 12, 6), sunday.date)
        assertEquals("a day off still lists the master", 1, sunday.staff.size)
        assertEquals(emptyList<Any>(), sunday.staff.single().workIntervals)
        val master = monday.staff.single()
        assertEquals(
            listOf("09:00" to "13:00", "14:00" to "18:00"),
            master.workIntervals.map { it.start.toLocalTime().toString() to it.end.toLocalTime().toString() },
        )
        assertEquals(OffsetDateTime.parse("2026-12-07T13:00:00+02:00"), master.breaks.single().start)
        val appointment = monday.appointments.single()
        assertEquals(master.staffId, appointment.staffId)
        assertEquals(AppointmentStatus.Confirmed, appointment.status)
        assertEquals(OffsetDateTime.parse("2026-12-07T10:00:00+02:00"), appointment.startsAt)
        assertEquals(15, appointment.bufferAfterMin)
        assertEquals("Ірина", appointment.clientName)
        assertEquals(listOf("Манікюр"), appointment.serviceNames)
    }

    @Test
    fun calendarPeriodErrorNamesTheField() = runTest {
        tokens.token = "t"
        reply(422, "calendar_422_validation_failed.json", "application/problem+json")

        val error = (source.calendar(LocalDate.of(2026, 12, 1), LocalDate.of(2026, 12, 7)) as ApiResult.Failure).error

        assertEquals(ProblemCode.VALIDATION_FAILED, error.problemCode)
        assertEquals(setOf("to"), (error as ApiError.Http).problem?.fieldErrors?.keys)
    }

    @Test
    fun platformProblemsOfTask127KeepTheirCodes() = runTest {
        tokens.token = "t"
        reply(412, "problem_412_version_mismatch.json", "application/problem+json")
        reply(428, "problem_428_precondition_required.json", "application/problem+json")
        reply(429, "problem_429_too_many_requests.json", "application/problem+json", "Retry-After", "17")

        val stale = (source.me() as ApiResult.Failure).error
        val noVersion = (source.me() as ApiResult.Failure).error
        val throttled = (source.me() as ApiResult.Failure).error

        assertEquals(412, (stale as ApiError.Http).status)
        assertEquals(ProblemCode.VERSION_MISMATCH, stale.problemCode)
        assertEquals(ProblemCode.PRECONDITION_REQUIRED, noVersion.problemCode)
        assertEquals(17L, (throttled as ApiError.RateLimited).retryAfterSeconds)
        assertEquals(ProblemCode.TOO_MANY_REQUESTS, throttled.problemCode)
    }

    @Test
    fun updateRequiredCarriesTheMinimumVersion() = runTest {
        reply(426, "problem_426_app_update_required.json", "application/problem+json")

        val error = (source.me() as ApiResult.Failure).error

        assertEquals(5, (error as ApiError.UpdateRequired).problem?.intExtension("min_app_version"))
        assertEquals(UpdateRequired(minAppVersion = 5), status.updateRequired.value)
    }

    @Test
    fun issuedTokenIsRead() = runTest {
        reply(201, "auth_token_201.json")

        val token = (source.issueToken("+380501111111", "123456", "device", "Pixel") as ApiResult.Success).value

        assertEquals("01a24a0a-0000-7000-8000-000000000000|" + "f".repeat(40), token.token)
        assertEquals(OffsetDateTime.parse("2027-03-06T08:32:18+02:00"), token.expiresAt)
    }

    @Test
    fun profileOfASoloOwnerWithoutNameIsRead() = runTest {
        tokens.token = "t"
        reply(200, "me_200.json")

        val me = (source.me() as ApiResult.Success).value

        assertNull(me.userName)
        assertEquals("01a24a0a-0034-7e8b-ac27-240f7c1cc021", me.tenantId)
        assertEquals("Майстер Альфа", me.tenantName)
        assertEquals(TenantMode.Solo, me.tenantMode)
        assertEquals(MembershipRole.Owner, me.role)
        assertEquals(ZoneId.of("Europe/Kyiv"), me.timeZone)
        assertEquals(listOf("Майстер Альфа"), me.staff.map { it.displayName })
    }

    @Test
    fun appointmentsOfTwoCursorPagesAreRead() = runTest {
        tokens.token = "t"
        reply(200, "appointments_page1_200.json")
        reply(200, "appointments_page2_200.json")

        val list = (source.appointments(LocalDate.of(2026, 12, 7), LocalDate.of(2026, 12, 7)) as ApiResult.Success).value

        server.takeRequest()
        val second = server.takeRequest()
        assertEquals("the app follows meta.next_cursor", true, second.url.queryParameter("cursor")?.isNotBlank())
        assertEquals(listOf("Тест Плейрайт", "Ірина Апі"), list.map { it.clientName })
        val booked = list[1]
        assertEquals(AppointmentStatus.Confirmed, booked.status)
        assertEquals(OffsetDateTime.parse("2026-12-07T10:45:00+02:00"), booked.startsAt)
        assertEquals(OffsetDateTime.parse("2026-12-07T12:15:00+02:00"), booked.endsAt)
        assertEquals("+380671234500", booked.clientPhone)
        assertEquals(listOf("Манікюр із покриттям гель-лаком"), booked.services)
        assertEquals(Money(65_000, "UAH"), booked.totalPrice)
        assertNull(booked.clientComment)
    }

    @Test
    fun wrongCodeIsAValidationProblemOfTheCodeField() = runTest {
        reply(422, "auth_token_422_login_code_invalid.json", "application/problem+json")

        val error = (source.issueToken("+380501111111", "000000", "device", "Pixel") as ApiResult.Failure).error

        error as ApiError.Http
        assertEquals(422, error.status)
        assertEquals("login_code_invalid", error.problem?.code)
        assertEquals(setOf("code"), error.problem?.fieldErrors?.keys)
    }

    @Test
    fun codeWithoutActiveMembershipKeepsItsProblemCode() = runTest {
        reply(403, "auth_token_403_no_active_membership.json", "application/problem+json")

        val error = (source.issueToken("+380503333333", "123456", "device", "Pixel") as ApiResult.Failure).error

        error as ApiError.Http
        assertEquals(403, error.status)
        assertEquals(ProblemCode.NO_ACTIVE_MEMBERSHIP, error.problem?.code)
    }

    private class Tokens : AuthTokenProvider {
        @Volatile var token: String? = null

        override fun currentToken(): String? = token

        override fun onUnauthorized(token: String) = Unit
    }
}
