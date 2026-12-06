package ua.nails.feature.settings

import app.cash.turbine.test
import androidx.compose.ui.test.junit4.v2.createComposeRule
import kotlinx.coroutines.test.runTest
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.navigation3.runtime.NavKey
import java.time.ZoneId
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.data.AppInfo
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Session
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.testing.FakeSessionRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.ui.navigation.BookingRulesKey
import ua.nails.core.ui.navigation.ServicesKey
import ua.nails.core.ui.navigation.WorkScheduleKey

@RunWith(RobolectricTestRunner::class)
class MoreScreenTest {
    @get:Rule(order = 0)
    val main = MainDispatcherRule()

    @get:Rule(order = 1)
    val compose = createComposeRule()

    @Test
    fun showsTheAccountAndSignsOutAfterConfirmation() {
        var signOuts = 0
        compose.setContent {
            NailsTheme {
                MoreScreen(
                    state = MoreUiState(
                        tenantName = "Майстер Альфа",
                        userPhone = "+380501111111",
                        role = MembershipRole.Owner,
                        isStudio = true,
                        versionName = "0.1.0",
                        versionCode = 1,
                    ),
                    onSignOut = { signOuts++ },
                )
            }
        }

        compose.onNodeWithText("Майстер Альфа").assertExists()
        compose.onNodeWithText("Власник студії").assertExists()
        compose.onNodeWithText("+380 50 111 11 11").assertExists()
        // Sign-out and the version are at the end of the list, under services, schedule and rules.
        compose.onNodeWithTag(TAG_MORE_LIST).performScrollToNode(hasText("Версія 0.1.0 (1)"))
        compose.onNodeWithText("Версія 0.1.0 (1)").assertExists()

        compose.onNodeWithTag(TAG_MORE_LIST).performScrollToNode(hasTestTag(TAG_SIGN_OUT))
        compose.onNodeWithTag(TAG_SIGN_OUT).performClick()
        compose.onNodeWithText("Вийти з облікового запису?").assertExists()
        assertEquals("nothing happens before confirmation", 0, signOuts)
        compose.onNodeWithTag(TAG_SIGN_OUT_CONFIRM).performClick()
        assertEquals(1, signOuts)
    }

    @Test
    fun servicesScheduleRulesAndSettingsOpenTheirScreens() {
        val opened = mutableListOf<NavKey>()
        compose.setContent {
            NailsTheme {
                MoreScreen(state = MoreUiState(tenantName = "Майстер Альфа"), onSignOut = {}, onOpen = { opened += it })
            }
        }

        compose.onNodeWithText("Послуги").assertExists()
        compose.onNodeWithTag(TAG_MORE_SERVICES).performClick()
        compose.onNodeWithTag(TAG_MORE_SCHEDULE).performClick()
        compose.onNodeWithTag(TAG_MORE_RULES).performClick()
        compose.onNodeWithTag(TAG_MORE_LIST).performScrollToNode(hasTestTag(TAG_MORE_SETTINGS))
        compose.onNodeWithTag(TAG_MORE_SETTINGS).performClick()

        assertEquals(listOf(ServicesKey, WorkScheduleKey, BookingRulesKey, SettingsKey), opened)
    }

    @Test
    fun viewModelMapsTheSessionAndSignsOut() = runTest {
        val session = Session(
            userName = "Олена",
            tenantName = "Студія",
            timeZone = ZoneId.of("Europe/Kyiv"),
            userPhone = "+380671234567",
            tenantUi = TenantUi(TenantMode.Studio, MembershipRole.Owner),
        )
        val sessions = FakeSessionRepository(session)
        val vm = MoreViewModel(sessions, AppInfo("0.1.0", 1))

        vm.state.test {
            val state = expectMostRecentItem()
            assertEquals("Студія", state.tenantName)
            assertEquals(true, state.isStudio)
            assertEquals("0.1.0", state.versionName)

            vm.signOut()
            assertEquals(1, sessions.logouts)
            assertNull(sessions.state.value)
            cancelAndIgnoreRemainingEvents()
        }
    }
}
