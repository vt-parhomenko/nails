package ua.nails.core.ui

import androidx.compose.material3.Button
import androidx.compose.material3.Text
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.NetworkStatus
import ua.nails.core.ui.network.OfflineBanner
import ua.nails.core.ui.update.UpdateRequiredScreen

/** Robolectric (SDK 36) Compose tests of the read-only offline mode (architecture 10.7). */
@RunWith(RobolectricTestRunner::class)
class OfflineUiTest {
    @get:Rule
    val compose = createComposeRule()

    private val kyiv = ZoneId.of("Europe/Kyiv")
    private val today = LocalDate.of(2026, 12, 7)

    @Test
    fun changeButtonsAreDisabledOfflineAndEnabledAgainOnline() {
        var status by mutableStateOf(NetworkStatus(isOnline = false))
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides status) {
                    // How every change button of the app is wired.
                    Button(onClick = {}, enabled = LocalNetworkStatus.current.canEdit, modifier = Modifier.testTag("change")) {
                        Text("Підтвердити")
                    }
                }
            }
        }

        compose.onNodeWithTag("change").assertIsNotEnabled()
        status = NetworkStatus(isOnline = true)
        compose.onNodeWithTag("change").assertIsEnabled()
    }

    @Test
    fun bannerTellsWhenTheDataWasLoaded() {
        var updatedAt by mutableStateOf<Instant?>(Instant.parse("2026-12-07T12:32:00Z"))
        compose.setContent { NailsTheme { OfflineBanner(updatedAt = updatedAt, zone = kyiv, today = today) } }

        compose.onNodeWithText("Немає зв’язку · оновлено о 14:32").assertExists()
        updatedAt = Instant.parse("2026-12-05T07:05:00Z")
        compose.onNodeWithText("Немає зв’язку · оновлено 5 грудня о 09:05").assertExists()
        updatedAt = null
        compose.onNodeWithText("Немає зв’язку").assertExists()
    }

    @Test
    fun updateScreenOffersTheUpdate() {
        var updates = 0
        compose.setContent { NailsTheme { UpdateRequiredScreen(onUpdate = { updates++ }) } }

        compose.onNodeWithText("Оновіть застосунок").assertExists()
        compose.onNodeWithText("Оновити").performClick()
        assertEquals(1, updates)
    }
}
