package ua.nails.app

import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithText
import dagger.hilt.android.testing.HiltAndroidRule
import dagger.hilt.android.testing.HiltAndroidTest
import dagger.hilt.android.testing.HiltTestApplication
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * Smoke test of the real app wiring (Hilt graph, MainActivity, Navigation 3, theme) on Robolectric SDK 36:
 * a fresh install opens on "Вхід". There is no emulator in CI; device checks are manual (plan 1.1.9).
 */
@HiltAndroidTest
@Config(application = HiltTestApplication::class)
@RunWith(RobolectricTestRunner::class)
class AppLaunchTest {
    @get:Rule(order = 0)
    val hilt = HiltAndroidRule(this)

    @get:Rule(order = 1)
    val compose = createAndroidComposeRule<MainActivity>()

    @Test
    fun freshInstallOpensSignIn() {
        // The session is read from DataStore on an IO thread before the first screen is chosen.
        compose.waitUntil(timeoutMillis = 10_000) {
            compose.onAllNodesWithText("Вхід").fetchSemanticsNodes().isNotEmpty()
        }
        compose.onNodeWithText("Вхід").assertExists()
        compose.onNodeWithText("Увійти").assertExists()
    }
}
