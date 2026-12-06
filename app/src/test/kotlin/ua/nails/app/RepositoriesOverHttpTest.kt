package ua.nails.app

import dagger.hilt.android.testing.HiltAndroidRule
import dagger.hilt.android.testing.HiltAndroidTest
import dagger.hilt.android.testing.HiltTestApplication
import java.io.File
import java.time.LocalDate
import javax.inject.Inject
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import okhttp3.Headers.Companion.headersOf
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import ua.nails.app.di.TestApi
import ua.nails.core.data.AvailabilityRepository
import ua.nails.core.data.BookingRulesRepository
import ua.nails.core.data.LandingRepository
import ua.nails.core.data.ProfileRepository
import ua.nails.core.data.ServicesRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.StatsRepository
import ua.nails.core.data.calendar.CalendarRepository
import ua.nails.core.datastore.SessionStore
import ua.nails.core.datastore.StoredSession
import ua.nails.core.model.ServiceChanges
import ua.nails.core.model.TenantProfileChanges
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode

/**
 * Repositories of `:core:data` over HTTP (plan 1.4.9, architecture 10.11: «репозиторії — mockwebserver3»): the real
 * Hilt graph, OkHttp with the app's interceptors, Retrofit, kotlinx.serialization, Room and DataStore; the server is a
 * MockWebServer answering with responses recorded from the real server (`core/network/src/test/resources/server-v0`).
 * `ServerContractV0Test` checks the network layer alone; this checks what the screens get.
 */
@HiltAndroidTest
@Config(application = HiltTestApplication::class)
@RunWith(RobolectricTestRunner::class)
class RepositoriesOverHttpTest {
    @get:Rule
    val hilt = HiltAndroidRule(this)

    @Inject lateinit var sessions: SessionStore

    @Inject lateinit var sessionRepository: SessionRepository

    @Inject lateinit var calendar: CalendarRepository

    @Inject lateinit var services: ServicesRepository

    @Inject lateinit var availability: AvailabilityRepository

    @Inject lateinit var bookingRules: BookingRulesRepository

    @Inject lateinit var profile: ProfileRepository

    @Inject lateinit var landing: LandingRepository

    @Inject lateinit var stats: StatsRepository

    private val server = MockWebServer()

    @Before
    fun setUp() {
        server.start()
        TestApi.baseUrl = server.url("/").toString()
        hilt.inject()
        runBlocking { sessions.save(StoredSession(token = "7|sanctum-token", tenantName = "Старе ім'я", timeZone = "Europe/Kyiv")) }
    }

    @After
    fun tearDown() {
        TestApi.baseUrl = null
        server.close()
    }

    @Test
    fun calendarRefreshFillsTheOfflineCacheWithEveryDay() = runBlocking {
        server.enqueue(fixture("calendar_200.json"))
        val from = LocalDate.of(2026, 12, 6)
        val to = LocalDate.of(2026, 12, 7)

        assertTrue(calendar.refresh(from, to) is ApiResult.Success)

        val request = server.takeRequest()
        assertEquals("/api/v1/calendar?from=2026-12-06&to=2026-12-07", request.target)
        assertApiHeaders(request)
        val cached = calendar.observeCached(from, to).first()
        assertEquals(setOf(from, to), cached.keys)
        assertTrue("the second day has appointments", cached.getValue(to).value.appointments.isNotEmpty())
    }

    @Test
    fun aNewTenantNameAlsoRefreshesTheSessionProfile() = runBlocking {
        server.enqueue(fixture("tenant_update_200.json"))
        server.enqueue(fixture("me_200.json"))

        val result = profile.update(version = 3, changes = TenantProfileChanges(name = "Демо-майстер"))

        assertEquals("Демо-майстер", (result as ApiResult.Success).value.name)
        val patch = server.takeRequest()
        assertEquals("PATCH", patch.method)
        assertEquals("/api/v1/tenant", patch.target)
        assertEquals("3", patch.headers["If-Match"])
        assertEquals("""{"name":"Демо-майстер"}""", patch.body?.utf8())
        assertEquals("/api/v1/me", server.takeRequest().target)
        assertEquals("«Ще» shows the name from GET /me", "Майстер Альфа", sessionRepository.session.first()?.tenantName)
    }

    @Test
    fun servicesTheCatalogAndStaffSettingsComeParsed() = runBlocking {
        server.enqueue(fixture("services_200.json"))
        server.enqueue(fixture("catalog_services_200.json"))
        server.enqueue(fixture("staff_services_200.json"))

        val list = (services.services() as ApiResult.Success).value
        val catalog = (services.catalog() as ApiResult.Success).value
        val staff = (services.staffServices("01a24bee-669f-7a24-b730-b5fdeb45dd9c") as ApiResult.Success).value

        assertTrue(list.isNotEmpty() && catalog.isNotEmpty() && staff.isNotEmpty())
        assertEquals(listOf("/api/v1/services", "/api/v1/catalog/services", "/api/v1/staff/01a24bee-669f-7a24-b730-b5fdeb45dd9c/services"), takeTargets(3))
    }

    @Test
    fun aStaleServiceChangeIsAVersionMismatchForTheScreen() = runBlocking {
        server.enqueue(fixture("problem_412_version_mismatch.json", code = 412, contentType = "application/problem+json"))

        val result = services.update("01a24bee-66ae-72d0-a6d7-227417f06353", version = 1, changes = ServiceChanges(durationMin = 90))

        val error = (result as ApiResult.Failure).error as ApiError.Http
        assertEquals(412, error.status)
        assertEquals(ProblemCode.VERSION_MISMATCH, error.problem?.code)
        assertEquals("1", server.takeRequest().headers["If-Match"])
    }

    @Test
    fun availabilityAsksForTheServiceMasterAndDays() = runBlocking {
        server.enqueue(fixture("availability_200.json"))
        val day = LocalDate.of(2026, 12, 10)

        val slots = availability.staffSlots("01a24bee-66ae-72d0-a6d7-227417f06353", emptyList(), "01a24bee-669f-7a24-b730-b5fdeb45dd9c", day, day)

        assertTrue(slots is ApiResult.Success)
        val url = server.takeRequest().url
        assertEquals("/api/v1/availability", url.encodedPath)
        assertEquals("01a24bee-66ae-72d0-a6d7-227417f06353", url.queryParameter("service"))
        assertEquals("01a24bee-669f-7a24-b730-b5fdeb45dd9c", url.queryParameter("staff"))
        assertEquals("2026-12-10", url.queryParameter("from"))
        assertEquals("2026-12-10", url.queryParameter("to"))
    }

    @Test
    fun bookingRulesAndPeriodsComeParsed() = runBlocking {
        server.enqueue(fixture("booking_rules_200.json"))
        server.enqueue(fixture("booking_rules_periods_200.json"))

        assertTrue(bookingRules.rules() is ApiResult.Success)
        assertTrue(bookingRules.periods() is ApiResult.Success)
        assertEquals(listOf("/api/v1/booking-rules", "/api/v1/booking-rules/periods"), takeTargets(2))
    }

    @Test
    fun landingPortfolioStatisticsAndCreditsComeParsed() = runBlocking {
        server.enqueue(fixture("landing_200.json"))
        server.enqueue(fixture("portfolio_200.json"))
        server.enqueue(fixture("stats_summary_200.json"))
        server.enqueue(fixture("usage_200.json"))

        assertTrue(landing.landing() is ApiResult.Success)
        assertTrue(landing.portfolio() is ApiResult.Success)
        val summary = (stats.summary(LocalDate.of(2026, 11, 6), LocalDate.of(2027, 1, 20), null) as ApiResult.Success).value
        val usage = (stats.usage() as ApiResult.Success).value

        assertEquals(22, summary.appointments.total)
        assertEquals(100, usage.remainingPercent)
        val targets = takeTargets(4)
        assertEquals(listOf("/api/v1/tenant/landing", "/api/v1/portfolio"), targets.take(2))
        assertTrue(targets[2], targets[2].startsWith("/api/v1/stats/summary?from=2026-11-06&to=2027-01-20"))
        assertEquals("/api/v1/usage", targets[3])
    }

    private fun takeTargets(count: Int): List<String> = List(count) { server.takeRequest().target }

    /** Every API call carries the session token and the app version (architecture 7.10, 10.13). */
    private fun assertApiHeaders(request: RecordedRequest) {
        assertEquals("Bearer 7|sanctum-token", request.headers["Authorization"])
        assertEquals("1", request.headers["X-App-Version"])
        assertTrue(request.headers["Accept"].orEmpty().contains("application/json"))
    }

    /** A response recorded from the real server; the same files `ServerContractV0Test` replays. */
    private fun fixture(name: String, code: Int = 200, contentType: String = "application/json"): MockResponse {
        val file = File(FIXTURES, name)
        check(file.isFile) { "No fixture ${file.absolutePath}" }
        return MockResponse(code = code, headers = headersOf("Content-Type", contentType), body = file.readText())
    }

    private companion object {
        /** Unit tests run in the module directory. */
        val FIXTURES = File("../core/network/src/test/resources/server-v0")
    }
}
