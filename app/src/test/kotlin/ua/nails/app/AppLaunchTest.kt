package ua.nails.app

import android.content.ComponentName
import android.content.Intent
import android.content.pm.ActivityInfo
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.test.core.app.ActivityScenario
import androidx.test.core.app.ApplicationProvider
import dagger.hilt.android.testing.HiltAndroidRule
import dagger.hilt.android.testing.HiltAndroidTest
import dagger.hilt.android.testing.HiltTestApplication
import javax.inject.Inject
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import ua.nails.app.navigation.AppLink
import ua.nails.app.navigation.TopLevelDestination
import ua.nails.app.navigation.tabTag
import ua.nails.core.datastore.SessionStore
import ua.nails.core.datastore.StoredSession
import ua.nails.feature.settings.TAG_MORE_LIST
import ua.nails.feature.settings.TAG_MORE_LANDING
import ua.nails.feature.settings.TAG_MORE_PROFILE
import ua.nails.feature.settings.TAG_MORE_RULES
import ua.nails.feature.settings.TAG_MORE_STATS
import ua.nails.feature.settings.TAG_MORE_SCHEDULE
import ua.nails.feature.settings.TAG_MORE_SERVICES
import ua.nails.feature.settings.TAG_SIGN_OUT
import ua.nails.feature.settings.TAG_SIGN_OUT_CONFIRM

/**
 * Smoke tests of the real app wiring (Hilt graph, MainActivity, gates, tabs with Navigation 3, session-scoped
 * ViewModels, theme) on Robolectric SDK 36. There is no emulator in CI; device checks are manual (plan 1.1.9).
 */
@HiltAndroidTest
@Config(application = HiltTestApplication::class)
@RunWith(RobolectricTestRunner::class)
class AppLaunchTest {
    @get:Rule(order = 0)
    val hilt = HiltAndroidRule(this)

    @get:Rule(order = 1)
    val compose = createEmptyComposeRule()

    @Inject
    lateinit var sessions: SessionStore

    private var scenario: ActivityScenario<MainActivity>? = null

    @Before
    fun setUp() = hilt.inject()

    @After
    fun tearDown() {
        scenario?.close()
    }

    private fun waitForText(text: String) = compose.waitUntil(timeoutMillis = 10_000) {
        compose.onAllNodesWithText(text).fetchSemanticsNodes().isNotEmpty()
    }

    @Test
    fun freshInstallOpensSignIn() {
        scenario = ActivityScenario.launch(MainActivity::class.java)

        // The session is read from DataStore on an IO thread before the first screen is chosen.
        waitForText("Вхід")
        compose.onNodeWithText("Увійти").assertExists()
        compose.onAllNodesWithTag(tabTag(TopLevelDestination.Today)).assertCountEquals(0)
    }

    @Test
    fun signedInMasterGetsTabsAndSignsOutFromMore() {
        runBlocking { sessions.save(StoredSession(token = "1|test", tenantName = "Майстер Альфа", timeZone = "Europe/Kyiv", role = "owner")) }
        scenario = ActivityScenario.launch(MainActivity::class.java)

        compose.waitUntil(timeoutMillis = 10_000) {
            compose.onAllNodesWithTag(tabTag(TopLevelDestination.Today)).fetchSemanticsNodes().isNotEmpty()
        }
        // "Сьогодні" is both the tab and the day title; the server is unreachable, so the day shows an error.
        compose.onNodeWithTag(tabTag(TopLevelDestination.More)).performClick()
        waitForText("Майстер Альфа")
        compose.onNodeWithTag(TAG_MORE_LIST).performScrollToNode(hasTestTag(TAG_SIGN_OUT))
        compose.onNodeWithTag(TAG_SIGN_OUT).performClick()
        compose.onNodeWithText("Вийти з облікового запису?").assertExists()
        compose.onNodeWithTag(TAG_SIGN_OUT_CONFIRM).performClick()

        waitForText("Вхід")
        compose.onAllNodesWithTag(tabTag(TopLevelDestination.Today)).assertCountEquals(0)
    }

    @Test
    fun linkFromPushOrWidgetOpensTheAppointmentOverToday() {
        runBlocking { sessions.save(StoredSession(token = "1|test", tenantName = "Майстер Альфа", timeZone = "Europe/Kyiv")) }
        val intent = Intent(ApplicationProvider.getApplicationContext(), MainActivity::class.java)
            .putExtra(AppLink.EXTRA_OPEN, AppLink.OPEN_APPOINTMENT)
            .putExtra(AppLink.EXTRA_ID, "01a24bff-8bd5-73ba-81cf-ed77ebcf34b1")
        scenario = ActivityScenario.launch(intent)

        // The details screen is on top of the "Сьогодні" tab; the server is unreachable, so it says so.
        waitForText("Запис")
        compose.onNodeWithTag(tabTag(TopLevelDestination.Today)).assertIsSelected()
    }

    @Test
    fun mainActivityIsSingleTopSoAStartFromOutsideReusesIt() {
        val context = ApplicationProvider.getApplicationContext<android.content.Context>()
        val info = context.packageManager.getActivityInfo(ComponentName(context, MainActivity::class.java), 0)

        assertEquals(ActivityInfo.LAUNCH_SINGLE_TOP, info.launchMode)
    }

    @Test
    fun clientsTabSitsBetweenTodayAndMoreAndOpensTheList() {
        runBlocking { sessions.save(StoredSession(token = "1|test", tenantName = "Майстер Альфа", timeZone = "Europe/Kyiv")) }
        scenario = ActivityScenario.launch(MainActivity::class.java)
        compose.waitUntil(timeoutMillis = 10_000) {
            compose.onAllNodesWithTag(tabTag(TopLevelDestination.Clients)).fetchSemanticsNodes().isNotEmpty()
        }
        assertEquals(
            "architecture 10.3 order",
            listOf(TopLevelDestination.Today, TopLevelDestination.Clients, TopLevelDestination.More),
            TopLevelDestination.entries,
        )

        compose.onNodeWithTag(tabTag(TopLevelDestination.Clients)).performClick()

        // The list is online only; the server is unreachable here, so the screen says so and offers a retry.
        waitForText("Ім’я або телефон")
        compose.onNodeWithTag(tabTag(TopLevelDestination.Clients)).assertIsSelected()
    }

    @Test
    fun servicesScheduleAndRulesOpenFromMoreAndBackReturnsThere() {
        runBlocking { sessions.save(StoredSession(token = "1|test", tenantName = "Майстер Альфа", timeZone = "Europe/Kyiv")) }
        scenario = ActivityScenario.launch(MainActivity::class.java)
        compose.waitUntil(timeoutMillis = 10_000) {
            compose.onAllNodesWithTag(tabTag(TopLevelDestination.More)).fetchSemanticsNodes().isNotEmpty()
        }
        compose.onNodeWithTag(tabTag(TopLevelDestination.More)).performClick()

        // Online-only screens: the server is unreachable here, so each opens with its title and a retry.
        listOf(TAG_MORE_SERVICES to "Послуги", TAG_MORE_SCHEDULE to "Графік роботи", TAG_MORE_RULES to "Правила запису").forEach { (tag, title) ->
            compose.waitUntil(timeoutMillis = 10_000) { compose.onAllNodesWithTag(TAG_MORE_LIST).fetchSemanticsNodes().isNotEmpty() }
            // «Ще» grew in plan 1.4.5: on a small screen the row may be below the fold.
            compose.onNodeWithTag(TAG_MORE_LIST).performScrollToNode(hasTestTag(tag))
            compose.onNodeWithTag(tag).performClick()
            compose.waitUntil(timeoutMillis = 10_000) { compose.onAllNodesWithText(title).fetchSemanticsNodes().size == 1 && compose.onAllNodesWithTag(tag).fetchSemanticsNodes().isEmpty() }
            compose.onNodeWithTag(tabTag(TopLevelDestination.More)).assertIsSelected()
            scenario!!.onActivity { it.onBackPressedDispatcher.onBackPressed() }
        }
        // Back on «Ще», scrolled as it was left.
        compose.waitUntil(timeoutMillis = 10_000) { compose.onAllNodesWithTag(TAG_MORE_RULES).fetchSemanticsNodes().isNotEmpty() }
    }

    @Test
    fun statsLandingAndProfileOpenFromMoreAndBackReturnsThere() {
        runBlocking { sessions.save(StoredSession(token = "1|test", tenantName = "Майстер Альфа", timeZone = "Europe/Kyiv")) }
        scenario = ActivityScenario.launch(MainActivity::class.java)
        compose.waitUntil(timeoutMillis = 10_000) {
            compose.onAllNodesWithTag(tabTag(TopLevelDestination.More)).fetchSemanticsNodes().isNotEmpty()
        }
        compose.onNodeWithTag(tabTag(TopLevelDestination.More)).performClick()

        // Plan 1.4.5; online-only screens with the server unreachable: each opens with its title.
        listOf(TAG_MORE_STATS to "Статистика", TAG_MORE_LANDING to "Моя сторінка", TAG_MORE_PROFILE to "Профіль").forEach { (tag, title) ->
            compose.waitUntil(timeoutMillis = 10_000) { compose.onAllNodesWithTag(TAG_MORE_LIST).fetchSemanticsNodes().isNotEmpty() }
            compose.onNodeWithTag(TAG_MORE_LIST).performScrollToNode(hasTestTag(tag))
            compose.onNodeWithTag(tag).performClick()
            compose.waitUntil(timeoutMillis = 10_000) { compose.onAllNodesWithText(title).fetchSemanticsNodes().size == 1 && compose.onAllNodesWithTag(tag).fetchSemanticsNodes().isEmpty() }
            compose.onNodeWithTag(tabTag(TopLevelDestination.More)).assertIsSelected()
            scenario!!.onActivity { it.onBackPressedDispatcher.onBackPressed() }
        }
        compose.waitUntil(timeoutMillis = 10_000) { compose.onAllNodesWithTag(TAG_MORE_LIST).fetchSemanticsNodes().isNotEmpty() }
    }

    @Test
    fun backFromAnotherTabReturnsToTheStartTab() {
        runBlocking { sessions.save(StoredSession(token = "1|test", tenantName = "Майстер Альфа", timeZone = "Europe/Kyiv")) }
        scenario = ActivityScenario.launch(MainActivity::class.java)
        compose.waitUntil(timeoutMillis = 10_000) {
            compose.onAllNodesWithTag(tabTag(TopLevelDestination.More)).fetchSemanticsNodes().isNotEmpty()
        }

        compose.onNodeWithTag(tabTag(TopLevelDestination.More)).performClick()
        waitForText("Майстер Альфа")
        scenario!!.onActivity { it.onBackPressedDispatcher.onBackPressed() }

        compose.waitUntil(timeoutMillis = 10_000) {
            compose.onAllNodesWithText("Майстер Альфа").fetchSemanticsNodes().isEmpty()
        }
        compose.onNodeWithTag(tabTag(TopLevelDestination.Today)).assertIsSelected()
    }
}
