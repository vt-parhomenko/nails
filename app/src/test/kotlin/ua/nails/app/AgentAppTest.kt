package ua.nails.app

import android.content.Context
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import androidx.compose.ui.test.isRoot
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import androidx.test.core.app.ActivityScenario
import androidx.test.core.app.ApplicationProvider
import dagger.hilt.android.testing.HiltAndroidRule
import dagger.hilt.android.testing.HiltAndroidTest
import dagger.hilt.android.testing.HiltTestApplication
import java.util.concurrent.CopyOnWriteArrayList
import javax.inject.Inject
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import okhttp3.Headers.Companion.headersOf
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import org.robolectric.shadows.ShadowNetworkCapabilities
import ua.nails.app.di.TestApi
import ua.nails.app.navigation.TopLevelDestination
import ua.nails.app.navigation.tabTag
import ua.nails.core.datastore.SessionStore
import ua.nails.core.datastore.StoredSession
import ua.nails.core.testing.saveScreenshot

/**
 * The assistant in the real app (plan 1.6.1): the microphone sits in the bottom bar of «Сьогодні», a tap opens the
 * assistant, a typed command goes to POST /agent/turns with the open day as its context, and a form hides the
 * microphone. The API is a MockWebServer; Robolectric SDK 36, the real Hilt graph.
 */
@HiltAndroidTest
// A phone of 360 × 640 dp, drawn natively: PNGs of the bar with the microphone and of the assistant for review.
@Config(application = HiltTestApplication::class, qualifiers = "w360dp-h640dp-xhdpi")
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@RunWith(RobolectricTestRunner::class)
class AgentAppTest {
    @get:Rule(order = 0)
    val hilt = HiltAndroidRule(this)

    @get:Rule(order = 1)
    val compose = createEmptyComposeRule()

    @Inject
    lateinit var sessions: SessionStore

    private val server = MockWebServer()
    private val turnRequests = CopyOnWriteArrayList<String>()
    private var scenario: ActivityScenario<MainActivity>? = null

    @Before
    fun setUp() {
        server.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse = answer(request)
        }
        server.start()
        TestApi.baseUrl = server.url("/").toString()
        // Robolectric's default network is not "validated": the app would count itself offline and hide the microphone.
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
        TestApi.baseUrl = null
        server.close()
    }

    private fun waitForTag(tag: String) = compose.waitUntil(timeoutMillis = 10_000) {
        compose.onAllNodesWithTag(tag).fetchSemanticsNodes().isNotEmpty()
    }

    private fun waitForText(text: String) = compose.waitUntil(timeoutMillis = 10_000) {
        compose.onAllNodesWithText(text).fetchSemanticsNodes().isNotEmpty()
    }

    @Test
    fun aTypedCommandGoesFromTheBarMicrophoneWithTheOpenDay() {
        runBlocking { sessions.save(StoredSession(token = "1|sanctum", tenantName = "Майстер Альфа", timeZone = "Europe/Kyiv")) }
        scenario = ActivityScenario.launch(MainActivity::class.java)
        waitForTag(tabTag(TopLevelDestination.Today))
        waitForTag(TAG_MIC)
        compose.onRoot().saveScreenshot("app-agent", "today-bar")

        // The first press asks for the microphone with an explanation; without it the assistant takes typed commands.
        compose.onNodeWithTag(TAG_MIC).performClick()
        waitForText("Мікрофон для голосових команд")
        compose.onNodeWithText("Не зараз").performClick()
        waitForText("Напишіть команду")
        compose.onNodeWithTag(TAG_INPUT).performTextInput("що в мене завтра?")
        compose.onNodeWithTag(TAG_SEND).performClick()

        compose.waitUntil(timeoutMillis = 10_000) { turnRequests.isNotEmpty() }
        val body = Json.parseToJsonElement(turnRequests.single()).jsonObject
        assertEquals("text", body["input"]?.jsonPrimitive?.content)
        assertEquals("що в мене завтра?", body["text"]?.jsonPrimitive?.content)
        assertEquals("the day on screen is today", "today", body["context"]?.jsonObject?.get("screen")?.jsonPrimitive?.content)
        waitForText("Помічник думає…")
        compose.onAllNodes(isRoot()).onLast().saveScreenshot("app-agent", "sheet")
    }

    @Test
    fun formsHaveNoMicrophone() {
        runBlocking { sessions.save(StoredSession(token = "1|sanctum", tenantName = "Майстер Альфа", timeZone = "Europe/Kyiv")) }
        scenario = ActivityScenario.launch(MainActivity::class.java)
        waitForTag(TAG_MIC)

        compose.onNodeWithTag(TAG_NEW_APPOINTMENT).performClick()
        compose.waitUntil(timeoutMillis = 10_000) { compose.onAllNodesWithTag(TAG_MIC).fetchSemanticsNodes().isEmpty() }
        compose.onNodeWithTag(tabTag(TopLevelDestination.Clients)).performClick()
        waitForTag(TAG_MIC)
    }

    private fun answer(request: RecordedRequest): MockResponse {
        val path = request.url.encodedPath
        return when {
            path == "/api/v1/me" -> json(200, ME)
            path == "/api/v1/calendar" -> json(200, calendar(request.url.queryParameter("from")!!, request.url.queryParameter("to")!!))
            path == "/api/v1/agent/turns" && request.method == "POST" -> {
                turnRequests += request.body?.utf8().orEmpty()
                json(
                    202,
                    """{"data":{"id":"01a24f30-fcd8-7051-94f6-487ce0002eb3","client_turn_id":"${clientTurnId(request)}","status":"queued",""" +
                        """"input":"text","transcript":"що в мене завтра?","message":null,"answer":null,"plan_id":null,""" +
                        """"clarification":null,"error":null,"created_at":"2026-12-07T08:00:00+00:00","finished_at":null}}""",
                )
            }
            else -> MockResponse(code = 404, headers = headersOf("Content-Type", "application/problem+json"), body = """{"status":404,"code":"not_found"}""")
        }
    }

    private fun clientTurnId(request: RecordedRequest): String =
        Json.parseToJsonElement(request.body?.utf8().orEmpty()).jsonObject["client_turn_id"]!!.jsonPrimitive.content

    private fun json(code: Int, body: String) = MockResponse(code = code, headers = headersOf("Content-Type", "application/json"), body = body)

    private fun calendar(from: String, to: String): String {
        val days = generateSequence(java.time.LocalDate.parse(from)) { it.plusDays(1) }
            .takeWhile { !it.isAfter(java.time.LocalDate.parse(to)) }
            .joinToString(",") { date ->
                """{"date":"$date","staff":[{"staff_id":"$STAFF","work_intervals":[{"start":"${date}T09:00:00+02:00","end":"${date}T18:00:00+02:00"}],""" +
                    """"breaks":[],"appointments":[]}]}"""
            }
        return """{"data":{"from":"$from","to":"$to","timezone":"Europe/Kyiv","calendar_version":1,"days":[$days]}}"""
    }

    private companion object {
        const val STAFF = "01a24a0a-2ccc-72e5-a3a3-700d8b50c7b0"
        const val ME = """{"data":{"user":{"id":"u1","name":"Олена"},"tenant":{"id":"t1","name":"Майстер Альфа","mode":"solo",""" +
            """"timezone":"Europe/Kyiv"},"role":"owner","staff_id":"$STAFF","staff":[{"id":"$STAFF","display_name":"Олена"}]}}"""

        // Tags of :feature:agent (internal there).
        const val TAG_MIC = "agent_mic"
        const val TAG_INPUT = "agent_input"
        const val TAG_SEND = "agent_send"

        // :feature:schedule, «Новий запис» of the day.
        const val TAG_NEW_APPOINTMENT = "today_new_appointment"
    }
}
