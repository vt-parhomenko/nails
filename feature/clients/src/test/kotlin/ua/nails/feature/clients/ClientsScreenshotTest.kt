package ua.nails.feature.clients

import androidx.compose.ui.test.junit4.v2.createComposeRule
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import ua.nails.core.model.Client
import ua.nails.core.testing.assertDrawnInEveryScheme

/** Screenshot test of plan 1.4.12: «Клієнти» in every color scheme, light and dark (the FAB is primaryContainer). */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(qualifiers = "w360dp-h640dp-xhdpi")
class ClientsScreenshotTest {
    @get:Rule
    val compose = createComposeRule()

    @Test
    fun clients() = compose.assertDrawnInEveryScheme(name = "clients", accent = { primaryContainer }) {
        ClientsScreen(
            state = ClientsUiState(
                clients = listOf(
                    Client(id = "c1", displayName = "Олена Демо", phone = "+380671234567", notes = null, visitsCount = 7),
                    Client(id = "c2", displayName = "Ірина", phone = "+380501112233", notes = null, visitsCount = 2),
                    Client(id = "c3", displayName = "Надія", phone = null, notes = null, isBlocked = true, blockedReason = "Не приходить"),
                ),
                shown = ClientsRequest(ClientsFilter.All, null),
            ),
        )
    }
}
