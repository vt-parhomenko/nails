package ua.nails.app

import android.content.Context
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.startup.InitializationProvider
import androidx.test.core.app.ActivityScenario
import androidx.test.core.app.ApplicationProvider
import dagger.hilt.android.testing.HiltAndroidRule
import dagger.hilt.android.testing.HiltAndroidTest
import dagger.hilt.android.testing.HiltTestApplication
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicInteger
import javax.inject.Inject
import kotlinx.coroutines.runBlocking
import mockwebserver3.Dispatcher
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
import org.robolectric.Robolectric
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.shadows.ShadowNetworkCapabilities
import ua.nails.app.di.TestApi
import ua.nails.app.navigation.TopLevelDestination
import ua.nails.app.navigation.tabTag
import ua.nails.core.data.refresh.DataLayerStartup
import ua.nails.core.datastore.SessionStore
import ua.nails.core.datastore.StoredSession

/**
 * Plan 1.4.7 in the real app: «Сьогодні» is open, a client books on the booking page, and the new appointment appears
 * without a manual refresh. The server is a MockWebServer playing the API and the Mercure hub: the app takes a
 * subscriber token, opens the SSE stream with it, the hub sends `calendar.changed` for today, and the open day reloads
 * `GET /calendar` (and, in the day grid, `GET /calendar/slots`) and shows the booking. Robolectric SDK 36, real Hilt
 * graph, real OkHttp SSE client.
 */
@HiltAndroidTest
// A phone screen: the day grid (plan 1.4.13, the main view) shows the day's tiles under its summary.
@Config(application = HiltTestApplication::class, qualifiers = "w393dp-h851dp-xxhdpi")
@RunWith(RobolectricTestRunner::class)
class RealtimeAppTest {
    @get:Rule(order = 0)
    val hilt = HiltAndroidRule(this)

    @get:Rule(order = 1)
    val compose = createEmptyComposeRule()

    @Inject
    lateinit var sessions: SessionStore

    @Inject
    lateinit var dataLayer: DataLayerStartup

    private val server = MockWebServer()
    private val booked = CountDownLatch(1)
    private val calendarRequests = AtomicInteger()
    private val slotRequests = AtomicInteger()
    private val hubRequests = AtomicInteger()
    private val hubAuthorization = mutableListOf<String?>()
    private var scenario: ActivityScenario<MainActivity>? = null

    @Before
    fun setUp() {
        server.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse = answer(request)
        }
        server.start()
        TestApi.baseUrl = server.url("/").toString()
        // Robolectric's default network is not "validated"; the app would count itself offline and keep no stream.
        val connectivity = ApplicationProvider.getApplicationContext<Context>().getSystemService(ConnectivityManager::class.java)
        val validated = ShadowNetworkCapabilities.newInstance().also {
            shadowOf(it).addCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET)
            shadowOf(it).addCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED)
        }
        shadowOf(connectivity).setNetworkCapabilities(connectivity.activeNetwork, validated)
        hilt.inject()
    }

    @After
    fun tearDown() {
        scenario?.close()
        booked.countDown()
        TestApi.baseUrl = null
        server.close()
    }

    @Test
    fun aWebBookingAppearsOnTheOpenDayWithoutARefresh() {
        runBlocking { sessions.save(StoredSession(token = "1|sanctum", tenantName = "Майстер Альфа", timeZone = "Europe/Kyiv")) }
        // What the app does at start: androidx.startup sets up ProcessLifecycleOwner (Robolectric runs no
        // initialization provider), NailsApplication.onCreate starts the data layer (the test application does not).
        Robolectric.setupContentProvider(InitializationProvider::class.java)
        dataLayer.start()
        scenario = ActivityScenario.launch(MainActivity::class.java)
        compose.waitUntil(timeoutMillis = 10_000) {
            compose.onAllNodesWithTag(tabTag(TopLevelDestination.Today)).fetchSemanticsNodes().isNotEmpty()
        }
        // waitForIdle lets the main looper run (Robolectric's is paused): the screen's coroutines resume on it.
        compose.waitUntil(timeoutMillis = 10_000) {
            compose.waitForIdle()
            calendarRequests.get() >= 1 && hubRequests.get() >= 1
        }
        compose.waitUntil(timeoutMillis = 10_000) { compose.onAllNodesWithText("Ірина", substring = true).fetchSemanticsNodes().isNotEmpty() }
        // A tile of one cell shows the first name only.
        assertTrue(compose.onAllNodesWithText("Realtime", substring = true).fetchSemanticsNodes().isEmpty())

        // The client books on the page: the hub tells the open app.
        booked.countDown()

        compose.waitUntil(timeoutMillis = 10_000) {
            compose.onAllNodesWithText("Realtime", substring = true).fetchSemanticsNodes().isNotEmpty()
        }
        assertTrue("the day was read again", calendarRequests.get() >= 2)
        // The day grid (plan 1.4.13, the main view) reads the free slots with the calendar: on the event too.
        compose.waitUntil(timeoutMillis = 10_000) { slotRequests.get() >= 2 }
        assertEquals("the hub got the subscriber token, not the API one", "Bearer mercure.jwt", hubAuthorization.first())
    }

    private fun answer(request: RecordedRequest): MockResponse {
        val path = request.url.encodedPath
        return when {
            path == "/api/v1/me" -> json(200, ME)
            path == "/api/v1/calendar" -> {
                calendarRequests.incrementAndGet()
                json(200, calendar(request.url.queryParameter("from")!!, request.url.queryParameter("to")!!, withBooking = booked.count == 0L))
            }
            path == "/api/v1/calendar/slots" -> {
                slotRequests.incrementAndGet()
                json(200, slots(request.url.queryParameter("from")!!, withBooking = booked.count == 0L))
            }
            path == "/api/v1/appointments" -> json(200, """{"data":[],"meta":{"next_cursor":null}}""")
            path == "/api/v1/realtime/token" && request.method == "POST" -> json(
                201,
                """{"data":{"token":"mercure.jwt","token_type":"Bearer","expires_at":"2026-12-07T11:00:00+02:00",""" +
                    """"subscribe_url":"${server.url("/.well-known/mercure")}?match=https%3A%2F%2Fexample.ua%2Frt%2Ft%2F1%2Fu%2F2","topics":[]}}""",
            )
            path == "/.well-known/mercure" -> {
                synchronized(hubAuthorization) { hubAuthorization += request.headers["Authorization"] }
                // The first stream waits for the booking; reconnections after it get the event at once.
                if (hubRequests.incrementAndGet() == 1) booked.await(30, TimeUnit.SECONDS)
                MockResponse(
                    code = 200,
                    headers = headersOf("Content-Type", "text/event-stream"),
                    body = ":\n\nevent: calendar.changed\ndata: {\"from\":\"2026-12-07\",\"to\":\"2026-12-07\"}\n\n",
                )
            }
            else -> MockResponse(code = 404, headers = headersOf("Content-Type", "application/problem+json"), body = """{"status":404,"code":"not_found"}""")
        }
    }

    private fun json(code: Int, body: String) = MockResponse(code = code, headers = headersOf("Content-Type", "application/json"), body = body)

    private fun calendar(from: String, to: String, withBooking: Boolean): String {
        val days = generateSequence(java.time.LocalDate.parse(from)) { it.plusDays(1) }
            .takeWhile { !it.isAfter(java.time.LocalDate.parse(to)) }
            .joinToString(",") { date ->
                val appointments = if (date.toString() != TODAY) {
                    emptyList()
                } else {
                    listOfNotNull(
                        appointment("01a24a0a-2ccc-72e5-a3a3-700d8b50c7b5", "confirmed", "12:00", "13:00", "Ірина", "Манікюр"),
                        if (withBooking) appointment("01a24a0a-2ccc-72e5-a3a3-700d8b50c7b6", "pending", "10:30", "11:30", "Realtime Клієнтка", "Педикюр") else null,
                    )
                }.joinToString(",")
                """{"date":"$date","staff":[{"staff_id":"$STAFF","work_intervals":[{"start":"${date}T09:00:00+02:00","end":"${date}T18:00:00+02:00"}],""" +
                    """"breaks":[],"appointments":[$appointments]}]}"""
            }
        return """{"data":{"from":"$from","to":"$to","timezone":"Europe/Kyiv","calendar_version":1,"days":[$days]}}"""
    }

    /** GET /calendar/slots of [date]: hourly seats around Ірина's appointment; the web booking takes 10:30–11:30. */
    private fun slots(date: String, withBooking: Boolean): String {
        val starts = listOf("10:00", "13:00", "14:00") + if (withBooking) emptyList() else listOf("11:00")
        val items = starts.sorted().joinToString(",") { start ->
            val end = "%02d:00".format(start.substring(0, 2).toInt() + 1)
            """{"start":"${date}T$start:00+02:00","end":"${date}T$end:00+02:00","offered":true,"not_offered_reason":null}"""
        }
        return """{"data":{"from":"$date","to":"$date","timezone":"Europe/Kyiv","calendar_version":1,"as_of":"${TODAY}T10:00:00+02:00",""" +
            """"service_id":null,"addon_ids":[],"staff":[{"staff_id":"$STAFF","online_booking":"enabled",""" +
            """"service":{"id":"s1","name":"Манікюр","duration_min":60},"days":[{"date":"$date","slot_step_min":60,"slots":[$items]}]}]}}"""
    }

    private fun appointment(id: String, status: String, start: String, end: String, client: String, service: String) =
        """{"id":"$id","status":"$status","starts_at":"${TODAY}T$start:00+02:00","ends_at":"${TODAY}T$end:00+02:00",""" +
            """"buffer_before_min":0,"buffer_after_min":0,"client_name":"$client","service_names":["$service"]}"""

    private companion object {
        /** TestAppModule's clock: 2026-12-07 10:00 in Kyiv. */
        const val TODAY = "2026-12-07"
        const val STAFF = "01a24a0a-0036-748b-8976-e406f40afcb5"
        const val ME = """{"data":{"user":{"id":"01a24a0a-0035-7e9b-8682-24ced8f6d0e4","name":"Олена","phone":"+380501111111"},""" +
            """"tenant":{"id":"01a24a0a-0034-7e8b-ac27-240f7c1cc021","name":"Майстер Альфа","slug":"alpha","mode":"solo","timezone":"Europe/Kyiv","currency":"UAH"},""" +
            """"role":"owner","staff_id":"$STAFF","staff":[{"id":"$STAFF","display_name":"Майстер Альфа"}]}}"""
    }
}
