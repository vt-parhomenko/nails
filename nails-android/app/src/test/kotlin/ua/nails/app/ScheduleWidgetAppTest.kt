package ua.nails.app

import android.appwidget.AppWidgetHostView
import android.appwidget.AppWidgetManager
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.view.View
import android.view.ViewGroup
import android.widget.AdapterView
import android.widget.RemoteViews
import android.widget.TextView
import androidx.glance.appwidget.compose
import androidx.test.core.app.ApplicationProvider
import androidx.work.ListenableWorker
import androidx.work.testing.TestListenableWorkerBuilder
import dagger.hilt.android.testing.HiltAndroidRule
import dagger.hilt.android.testing.HiltAndroidTest
import dagger.hilt.android.testing.HiltTestApplication
import java.time.LocalDate
import java.time.LocalTime
import java.util.concurrent.CopyOnWriteArrayList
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
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import ua.nails.app.di.TestApi
import ua.nails.app.navigation.AppLink
import ua.nails.core.data.SessionRepository
import ua.nails.core.datastore.SessionStore
import ua.nails.core.datastore.StoredSession
import ua.nails.core.designsystem.theme.NailsWidgetTokens
import ua.nails.feature.widget.ScheduleWidget
import ua.nails.feature.widget.ScheduleWidgetLinks
import ua.nails.feature.widget.ScheduleWidgetReceiver
import ua.nails.feature.widget.ScheduleWidgetWorker

/**
 * Plan 1.4.11 in the real app graph (Hilt, Room cache, DataStore session; the API is a MockWebServer): the widget's
 * background work brings a new booking into the widget without the app being opened, sign-out leaves no personal data
 * in it, and its taps open the right screens.
 */
@HiltAndroidTest
@Config(application = HiltTestApplication::class, qualifiers = "uk")
@RunWith(RobolectricTestRunner::class)
class ScheduleWidgetAppTest {
    @get:Rule
    val hilt = HiltAndroidRule(this)

    @Inject
    lateinit var sessions: SessionStore

    @Inject
    lateinit var sessionRepository: SessionRepository

    @Inject
    lateinit var links: ScheduleWidgetLinks

    private val context = ApplicationProvider.getApplicationContext<Context>()
    private val server = MockWebServer()
    private val calendarRequests = CopyOnWriteArrayList<String>()
    private val slotRequests = CopyOnWriteArrayList<String>()

    @Volatile
    private var booked = false

    @Before
    fun setUp() {
        server.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse = answer(request)
        }
        server.start()
        TestApi.baseUrl = server.url("/").toString()
        hilt.inject()
        runBlocking { sessions.save(StoredSession(token = "1|sanctum", tenantName = "Майстер Альфа", timeZone = "Europe/Kyiv", staffId = STAFF)) }
    }

    @After
    fun tearDown() {
        TestApi.baseUrl = null
        server.close()
    }

    @Test
    fun aNewBookingReachesTheWidgetWithoutOpeningTheApp() = runBlocking {
        assertEquals(ListenableWorker.Result.success(), runWorker())
        val before = drawWidget()
        assertTrue("$before", before.any { "Ірина" in it })
        assertTrue("$before", before.none { "Нова Клієнтка" in it })

        // A client books on the booking page; the app stays closed, the periodic work runs.
        booked = true
        assertEquals(ListenableWorker.Result.success(), runWorker())
        val after = drawWidget()

        assertTrue("$after", after.any { "Нова Клієнтка" in it })
        assertTrue("$after", after.any { "Педикюр" in it })
        assertEquals("one GET /calendar for today and six more each time", listOf("$TODAY..2026-12-13", "$TODAY..2026-12-13"), calendarRequests)
    }

    @Test
    fun theStripOfTheDayShowsTheSeatsOpenForClientsFromWhatTheWorkerKept() = runBlocking {
        // Plan 1.4.13: the worker keeps GET /calendar/slots next to the calendar; the widget draws only from caches.
        runWorker()
        val drawn = drawWidget()

        assertEquals(listOf("$TODAY..2026-12-13"), slotRequests)
        assertTrue("$drawn", drawn.any { it == "Відкрито для клієнтів: 1" })
        assertTrue("the seats' times: $drawn", drawn.containsAll(listOf("14:00", "16:00")))

        sessionRepository.logout()
        val signedOut = drawWidget()
        assertTrue("$signedOut", signedOut.none { "Відкрито для клієнтів" in it || it == "14:00" })
    }

    @Test
    fun signOutLeavesNoPersonalDataInTheWidget() = runBlocking {
        runWorker()
        val signedIn = drawWidget()
        for (text in PERSONAL) assertTrue("$text in $signedIn", signedIn.any { text in it })

        sessionRepository.logout()
        val signedOut = drawWidget()

        assertTrue("$signedOut", signedOut.any { "Увійдіть" in it })
        for (text in PERSONAL) assertTrue("$text after sign-out in $signedOut", signedOut.none { text in it })
        // A worker that runs after sign-out loads nothing.
        val requests = calendarRequests.size
        runWorker()
        assertEquals(requests, calendarRequests.size)
    }

    @Test
    fun tapsOpenTheAppointmentTheDayAndTheWeekInTheApp() {
        val day = LocalDate.parse(TODAY)
        assertEquals(AppLink.Appointment(APPOINTMENT), AppLink.fromIntent(links.appointment(context, APPOINTMENT)))
        assertEquals(AppLink.Day(day), AppLink.fromIntent(links.day(context, day)))
        assertEquals(AppLink.Week(day), AppLink.fromIntent(links.week(context, day)))
        assertEquals(
            AppLink.Book(day, LocalTime.of(11, 30), STAFF),
            AppLink.fromIntent(links.book(context, day, LocalTime.of(11, 30), STAFF)),
        )
        assertEquals(null, AppLink.fromIntent(links.app(context)))
        for (intent in listOf(links.app(context), links.appointment(context, APPOINTMENT), links.day(context, day))) {
            assertEquals(ComponentName(context, MainActivity::class.java), intent.component)
        }
    }

    @Test
    fun theWidgetIsDeclaredForTheLauncher() {
        val receivers = context.packageManager.queryBroadcastReceivers(
            Intent(AppWidgetManager.ACTION_APPWIDGET_UPDATE).setPackage(context.packageName),
            PackageManager.GET_META_DATA,
        )
        val widget = receivers.single { it.activityInfo.name == ScheduleWidgetReceiver::class.java.name }
        assertTrue(widget.activityInfo.exported)
        assertTrue(widget.activityInfo.metaData.containsKey(AppWidgetManager.META_DATA_APPWIDGET_PROVIDER))
    }

    private suspend fun runWorker(): ListenableWorker.Result =
        TestListenableWorkerBuilder<ScheduleWidgetWorker>(context).build().doWork()

    private suspend fun drawWidget(): List<String> =
        ScheduleWidget().compose(context, size = NailsWidgetTokens.regularSize).texts(context)

    /** Texts the launcher would show, list rows included (applied in an AppWidgetHostView, as by a launcher). */
    private fun RemoteViews.texts(context: Context): List<String> {
        val texts = mutableListOf<String>()
        fun collect(view: View) {
            when (view) {
                is TextView -> view.text?.toString()?.takeIf { it.isNotBlank() }?.let(texts::add)
                is AdapterView<*> -> view.adapter?.let { adapter -> repeat(adapter.count) { collect(adapter.getView(it, null, view)) } }
                is ViewGroup -> repeat(view.childCount) { collect(view.getChildAt(it)) }
            }
        }
        collect(apply(context, AppWidgetHostView(context)))
        return texts
    }

    private fun answer(request: RecordedRequest): MockResponse {
        val path = request.url.encodedPath
        return when (path) {
            "/api/v1/calendar" -> {
                val from = request.url.queryParameter("from")!!
                val to = request.url.queryParameter("to")!!
                calendarRequests += "$from..$to"
                json(200, calendar(from, to))
            }
            "/api/v1/calendar/slots" -> {
                val from = request.url.queryParameter("from")!!
                val to = request.url.queryParameter("to")!!
                slotRequests += "$from..$to"
                json(200, slots(from, to))
            }
            "/api/v1/auth/logout", "/api/v1/auth/token" -> MockResponse(code = 204)
            else -> MockResponse(code = 404, headers = headersOf("Content-Type", "application/problem+json"), body = """{"status":404,"code":"not_found"}""")
        }
    }

    private fun json(code: Int, body: String) = MockResponse(code = code, headers = headersOf("Content-Type", "application/json"), body = body)

    private fun calendar(from: String, to: String): String {
        val days = generateSequence(LocalDate.parse(from)) { it.plusDays(1) }
            .takeWhile { !it.isAfter(LocalDate.parse(to)) }
            .joinToString(",") { date ->
                val appointments = if (date.toString() != TODAY) {
                    ""
                } else {
                    listOfNotNull(
                        appointment(APPOINTMENT, "confirmed", "12:00", "13:00", "Ірина", "Манікюр"),
                        if (booked) appointment(NEW_APPOINTMENT, "pending", "15:00", "16:00", "Нова Клієнтка", "Педикюр") else null,
                    ).joinToString(",")
                }
                """{"date":"$date","staff":[{"staff_id":"$STAFF","work_intervals":[{"start":"${date}T09:00:00+02:00","end":"${date}T18:00:00+02:00"}],""" +
                    """"breaks":[],"appointments":[$appointments]}]}"""
            }
        return """{"data":{"from":"$from","to":"$to","timezone":"Europe/Kyiv","calendar_version":1,"days":[$days]}}"""
    }

    /** Today: 14:00 open for clients, 16:00 held back; the same calendar version as [calendar], computed "now". */
    private fun slots(from: String, to: String): String {
        fun slot(start: String, end: String, reason: String?): String =
            """{"start":"${TODAY}T$start:00+02:00","end":"${TODAY}T$end:00+02:00","offered":${reason == null},""" +
                """"not_offered_reason":${if (reason == null) "null" else "\"$reason\""}}"""
        val day = """{"date":"$TODAY","slot_step_min":60,"slots":[${slot("14:00", "15:00", null)},${slot("16:00", "17:00", "compaction")}]}"""
        return """{"data":{"from":"$from","to":"$to","timezone":"Europe/Kyiv","calendar_version":1,"as_of":"${TODAY}T10:00:00+02:00",""" +
            """"service_id":null,"addon_ids":[],"staff":[{"staff_id":"$STAFF","online_booking":"enabled",""" +
            """"service":{"id":"01a24a0a-0036-748b-8976-e406f40afcb9","name":"Манікюр","duration_min":60},"days":[$day]}]}}"""
    }

    private fun appointment(id: String, status: String, start: String, end: String, client: String, service: String) =
        """{"id":"$id","status":"$status","starts_at":"${TODAY}T$start:00+02:00","ends_at":"${TODAY}T$end:00+02:00",""" +
            """"buffer_before_min":0,"buffer_after_min":0,"client_name":"$client","service_names":["$service"]}"""

    private companion object {
        /** TestAppModule's clock: 2026-12-07 10:00 in Kyiv. */
        const val TODAY = "2026-12-07"
        const val STAFF = "01a24a0a-0036-748b-8976-e406f40afcb5"
        const val APPOINTMENT = "01a24a0a-2ccc-72e5-a3a3-700d8b50c7b5"
        const val NEW_APPOINTMENT = "01a24a0a-2ccc-72e5-a3a3-700d8b50c7b6"
        val PERSONAL = listOf("Ірина", "Манікюр", "12:00")
    }
}
