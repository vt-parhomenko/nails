package ua.nails.feature.settings

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextReplacement
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.CreditState
import ua.nails.core.model.CreditUsage
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.MicPressMode
import ua.nails.core.model.SpeechRecognition
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.model.VoicePreferences
import ua.nails.core.testing.FakeAppearanceRepository
import ua.nails.core.testing.FakeLandingRepository
import ua.nails.core.testing.FakePhotoPreparer
import ua.nails.core.testing.FakeProfileRepository
import ua.nails.core.testing.FakeStatsRepository
import ua.nails.core.testing.FakeVoicePreferencesRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestLanding
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.NetworkStatus
import ua.nails.core.ui.tenant.LocalTenantUi

/** «Профіль», «Лендінг», «Портфоліо» and the new parts of «Налаштування» (plan 1.4.5) on the real screens. */
@RunWith(RobolectricTestRunner::class)
class LandingUiTest {
    @get:Rule(order = 0)
    val main = MainDispatcherRule()

    @get:Rule(order = 1)
    val compose = createComposeRule()

    private val owner = TenantUi(TenantMode.Solo, MembershipRole.Owner)
    private val studioMaster = TenantUi(TenantMode.Studio, MembershipRole.Master)

    @Test
    fun theOwnerEditsTheProfileAndSavesOnlyTheChange() {
        val repository = FakeProfileRepository()
        val vm = ProfileViewModel(repository)
        compose.setContent {
            val state by vm.state.collectAsState()
            NailsTheme { CompositionLocalProvider(LocalTenantUi provides owner) { ProfileScreen(state, vm.effects, actions(vm)) } }
        }

        compose.onNodeWithTag(TAG_PROFILE_SAVE).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_PROFILE_INSTAGRAM).performTextReplacement("olena.nails")
        compose.onNodeWithTag(TAG_PROFILE_PRECISION_DISTRICT).performClick()
        compose.onNodeWithTag(TAG_PROFILE_SAVE).assertIsEnabled().performClick()

        val changes = repository.updates.single().second
        assertEquals("olena.nails", changes.instagramUsername?.value)
        assertEquals(ua.nails.core.model.AddressPrecision.District, changes.addressPrecision)
        assertEquals(null, changes.city)
        compose.onNodeWithText("Збережено. Сторінка майстра оновиться за хвилину.").assertExists()
    }

    @Test
    fun aStudioMasterOnlyReadsTheProfileAndTheLanding() {
        val profile = ProfileViewModel(FakeProfileRepository())
        val landing = LandingViewModel(FakeLandingRepository(), FakeProfileRepository(), FakePhotoPreparer())
        var screen by androidx.compose.runtime.mutableStateOf("profile")
        compose.setContent {
            val profileState by profile.state.collectAsState()
            val landingState by landing.state.collectAsState()
            NailsTheme {
                CompositionLocalProvider(LocalTenantUi provides studioMaster) {
                    if (screen == "profile") ProfileScreen(profileState) else LandingScreen(landingState)
                }
            }
        }

        compose.onNodeWithText("Профіль змінює власник студії.").assertExists()
        compose.onNodeWithTag(TAG_PROFILE_NAME).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_PROFILE_SAVE).assertDoesNotExist()

        screen = "landing"
        compose.onNodeWithText("Сторінку змінює власник студії.").assertExists()
        compose.onNodeWithTag(TAG_LANDING_PUBLISH).assertDoesNotExist()
        compose.onNodeWithTag(TAG_LANDING_SLUG).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_LANDING_OPEN).assertIsEnabled()
    }

    @Test
    fun offlineTheLandingIsReadOnly() {
        val landings = FakeLandingRepository(TestLanding.landing(publishedAt = null))
        val vm = LandingViewModel(landings, FakeProfileRepository(), FakePhotoPreparer())
        compose.setContent {
            val state by vm.state.collectAsState()
            NailsTheme {
                CompositionLocalProvider(LocalTenantUi provides owner, LocalNetworkStatus provides NetworkStatus(isOnline = false)) { LandingScreen(state) }
            }
        }

        compose.onNodeWithText("Немає зв’язку").assertExists()
        compose.onNodeWithTag(TAG_LANDING_PUBLISH).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_LANDING_SAVE).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_LANDING_LIST).performScrollToNode(hasTestTag(TAG_PHOTO_PICK_PREFIX + "hero"))
        compose.onNodeWithTag(TAG_PHOTO_PICK_PREFIX + "hero").assertIsNotEnabled()
        compose.onNodeWithTag(TAG_LANDING_LIST).performScrollToNode(hasTestTag(TAG_LANDING_HEADLINE))
        compose.onNodeWithTag(TAG_LANDING_HEADLINE).assertIsNotEnabled()
    }

    @Test
    fun theOwnerChangesTheLandingAndPublishes() {
        val landings = FakeLandingRepository(TestLanding.landing(publishedAt = null))
        val vm = LandingViewModel(landings, FakeProfileRepository(), FakePhotoPreparer())
        compose.setContent {
            val state by vm.state.collectAsState()
            NailsTheme {
                CompositionLocalProvider(LocalTenantUi provides owner) {
                    LandingScreen(state, vm.effects, LandingActions(onHeadline = vm::onHeadline, onAccent = vm::onAccent, onPublish = vm::publish, onSave = vm::save))
                }
            }
        }

        compose.onNodeWithText("Ще не опубліковано").assertExists()
        compose.onNodeWithTag(TAG_LANDING_LIST).performScrollToNode(hasTestTag(TAG_LANDING_HEADLINE))
        compose.onNodeWithTag(TAG_LANDING_HEADLINE).performTextReplacement("Манікюр біля метро")
        compose.onNodeWithTag(TAG_LANDING_LIST).performScrollToNode(hasTestTag(TAG_ACCENT_PREFIX + "teal"))
        compose.onNodeWithTag(TAG_ACCENT_PREFIX + "teal").performClick().assertIsSelected()
        compose.onNodeWithTag(TAG_LANDING_PUBLISH).performClick()

        assertEquals("Манікюр біля метро", landings.saved.single().headline)
        assertEquals("teal", landings.saved.single().accentColor)
        assertEquals(1, landings.publishes)
        compose.onNodeWithText("Опубліковано. Сторінка оновиться за хвилину.").assertExists()
    }

    @Test
    fun portfolioOfflineHidesAddingAndDisablesTheMenu() {
        val landings = FakeLandingRepository().apply { portfolio = mutableListOf(TestLanding.item("a", 0, "Френч")) }
        val vm = PortfolioViewModel(landings, FakePhotoPreparer())
        var online by androidx.compose.runtime.mutableStateOf(true)
        compose.setContent {
            val state by vm.state.collectAsState()
            NailsTheme {
                CompositionLocalProvider(LocalTenantUi provides owner, LocalNetworkStatus provides NetworkStatus(online)) { PortfolioScreen(state) }
            }
        }

        compose.onNodeWithText("Портфоліо · 1 з 30").assertExists()
        compose.onNodeWithText("Френч").assertExists()
        compose.onNodeWithTag(TAG_PORTFOLIO_ADD).assertExists()
        compose.onNodeWithTag(TAG_PORTFOLIO_MENU_PREFIX + "a").assertIsEnabled()

        online = false
        compose.onNodeWithTag(TAG_PORTFOLIO_ADD).assertDoesNotExist()
        compose.onNodeWithTag(TAG_PORTFOLIO_MENU_PREFIX + "a").assertIsNotEnabled()
    }

    @Test
    fun voiceChoiceIsKeptAndCreditsAreShownInPercent() = runTest {
        val voices = FakeVoicePreferencesRepository()
        val stats = FakeStatsRepository().apply {
            usageResult = ua.nails.core.network.ApiResult.Success(CreditUsage(15, CreditState.Low, java.time.LocalDate.of(2026, 12, 31), aiDailyLimitReached = false))
        }
        val vm = SettingsViewModel(FakeAppearanceRepository(), voices, stats, FakeProfileRepository())
        vm.onVisible()
        compose.setContent {
            val state by vm.state.collectAsState()
            NailsTheme { SettingsScreen(state = state, onRecognition = vm::selectRecognition, onPressMode = vm::selectPressMode) }
        }

        compose.onNodeWithTag(TAG_SETTINGS_CREDITS).assertExists()
        compose.onNodeWithText("Залишилось 15%").assertExists()
        compose.onNodeWithText("Залишилось мало", substring = true).assertExists()
        compose.onNodeWithTag(TAG_SETTINGS_LIST).performScrollToNode(hasTestTag(TAG_RECOGNITION_PREFIX + "device"))
        compose.onNodeWithTag(TAG_RECOGNITION_PREFIX + "server").assertIsSelected()
        compose.onNodeWithTag(TAG_RECOGNITION_PREFIX + "device").performClick()
        compose.onNodeWithTag(TAG_SETTINGS_LIST).performScrollToNode(hasTestTag(TAG_PRESS_PREFIX + "toggle"))
        compose.onNodeWithTag(TAG_PRESS_PREFIX + "toggle").performClick()

        assertEquals(VoicePreferences(SpeechRecognition.Device, MicPressMode.Toggle), voices.preferences.first())
        assertTrue(stats.usageCalls >= 1)
    }

    @Test
    fun withoutUsageTheCreditsRowIsHidden() {
        val stats = FakeStatsRepository().apply { usageResult = ua.nails.core.network.ApiResult.Failure(ua.nails.core.network.ApiError.Http(404, null)) }
        val vm = SettingsViewModel(FakeAppearanceRepository(), FakeVoicePreferencesRepository(), stats, FakeProfileRepository())
        vm.onVisible()
        compose.setContent {
            val state by vm.state.collectAsState()
            NailsTheme { SettingsScreen(state = state) }
        }

        compose.onNodeWithTag(TAG_SETTINGS_PROFILE).assertExists()
        compose.onNodeWithTag(TAG_SETTINGS_CREDITS).assertDoesNotExist()
    }

    private fun actions(vm: ProfileViewModel) = ProfileActions(
        onName = vm::onName,
        onCity = vm::onCity,
        onAddress = vm::onAddress,
        onPrecision = vm::onPrecision,
        onPhone = vm::onPhone,
        onInstagram = vm::onInstagram,
        onViber = vm::onViber,
        onSave = vm::save,
    )
}
