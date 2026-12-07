package ua.nails.app

import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.core.view.WindowCompat
import androidx.test.core.app.ActivityScenario
import dagger.hilt.android.testing.HiltAndroidRule
import dagger.hilt.android.testing.HiltAndroidTest
import dagger.hilt.android.testing.HiltTestApplication
import javax.inject.Inject
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import ua.nails.app.navigation.TopLevelDestination
import ua.nails.app.navigation.tabTag
import ua.nails.core.data.AppearanceRepository
import ua.nails.core.datastore.SessionStore
import ua.nails.core.datastore.StoredSession
import ua.nails.core.designsystem.theme.nailsColorScheme
import ua.nails.core.model.Appearance
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.model.ThemeMode
import ua.nails.core.testing.mostCommonColor
import ua.nails.feature.settings.TAG_MODE_PREFIX
import ua.nails.feature.settings.TAG_MORE_LIST
import ua.nails.feature.settings.TAG_MORE_SETTINGS
import ua.nails.feature.settings.TAG_SCHEME_PREFIX
import ua.nails.feature.settings.TAG_SETTINGS_LIST

/**
 * Color schemes in the real app (plan 1.4.12): a new user sees violet; a scheme or mode chosen in «Налаштування»
 * recolors the whole app at once, in the same activity, and stays after a restart. Robolectric SDK 36 with native
 * graphics, real Hilt graph and DataStore.
 */
@HiltAndroidTest
@Config(application = HiltTestApplication::class, qualifiers = "w360dp-h640dp-xhdpi")
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@RunWith(RobolectricTestRunner::class)
class AppearanceTest {
    @get:Rule(order = 0)
    val hilt = HiltAndroidRule(this)

    @get:Rule(order = 1)
    val compose = createEmptyComposeRule()

    @Inject
    lateinit var sessions: SessionStore

    @Inject
    lateinit var appearances: AppearanceRepository

    private var scenario: ActivityScenario<MainActivity>? = null

    @Before
    fun setUp() = hilt.inject()

    @After
    fun tearDown() {
        scenario?.close()
    }

    private fun waitForTag(tag: String) = compose.waitUntil(timeoutMillis = 10_000) {
        compose.onAllNodesWithTag(tag).fetchSemanticsNodes().isNotEmpty()
    }

    private fun background() = compose.onRoot().captureToImage().mostCommonColor()

    private fun expectedBackground(name: ColorSchemeName, dark: Boolean) = nailsColorScheme(name, dark).background

    @Test
    fun newUserSeesVioletOnTheSignInScreen() {
        scenario = ActivityScenario.launch(MainActivity::class.java)
        compose.waitUntil(timeoutMillis = 10_000) { compose.onAllNodesWithText("Вхід").fetchSemanticsNodes().isNotEmpty() }

        // Robolectric's system theme is light.
        assertEquals(expectedBackground(ColorSchemeName.Violet, dark = false), background())
        assertEquals(Appearance(ColorSchemeName.Violet, ThemeMode.System), runBlocking { appearances.appearance.first() })
    }

    @Test
    fun schemeAndModeChosenInSettingsRecolorTheAppAtOnceAndStayAfterRestart() {
        runBlocking { sessions.save(StoredSession(token = "1|test", tenantName = "Майстер Альфа", timeZone = "Europe/Kyiv")) }
        scenario = ActivityScenario.launch(MainActivity::class.java)
        waitForTag(tabTag(TopLevelDestination.More))
        val activity = activity()
        compose.onNodeWithTag(tabTag(TopLevelDestination.More)).performClick()
        waitForTag(TAG_MORE_LIST)
        compose.onNodeWithTag(TAG_MORE_LIST).performScrollToNode(hasTestTag(TAG_MORE_SETTINGS))
        compose.onNodeWithTag(TAG_MORE_SETTINGS).performClick()
        waitForTag(TAG_SETTINGS_LIST)

        compose.onNodeWithTag(TAG_SCHEME_PREFIX + "green").performClick()
        compose.waitUntil(timeoutMillis = 10_000) { background() == expectedBackground(ColorSchemeName.Green, dark = false) }

        compose.onNodeWithTag(TAG_SETTINGS_LIST).performScrollToNode(hasTestTag(TAG_MODE_PREFIX + "dark"))
        compose.onNodeWithTag(TAG_MODE_PREFIX + "dark").performClick()
        compose.waitUntil(timeoutMillis = 10_000) { background() == expectedBackground(ColorSchemeName.Green, dark = true) }
        // Light status bar icons over the dark theme, although the system is light.
        scenario!!.onActivity { assertFalse(WindowCompat.getInsetsController(it.window, it.window.decorView).isAppearanceLightStatusBars) }

        // Same activity: no restart. Other screens follow too.
        assertSame(activity, activity())
        scenario!!.onActivity { it.onBackPressedDispatcher.onBackPressed() }
        compose.onNodeWithTag(tabTag(TopLevelDestination.Today)).performClick()
        compose.waitForIdle()
        assertEquals(expectedBackground(ColorSchemeName.Green, dark = true), background())

        scenario!!.close()
        scenario = ActivityScenario.launch(MainActivity::class.java)
        waitForTag(tabTag(TopLevelDestination.Today))
        compose.waitUntil(timeoutMillis = 10_000) { background() == expectedBackground(ColorSchemeName.Green, dark = true) }
        assertTrue(runBlocking { appearances.appearance.first() } == Appearance(ColorSchemeName.Green, ThemeMode.Dark))
    }

    private fun activity(): MainActivity {
        var current: MainActivity? = null
        scenario!!.onActivity { current = it }
        return checkNotNull(current)
    }
}
