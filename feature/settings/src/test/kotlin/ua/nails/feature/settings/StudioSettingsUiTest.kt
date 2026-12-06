package ua.nails.feature.settings

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsNotSelected
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextReplacement
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.Appearance
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Patch
import ua.nails.core.model.StaffChanges
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.testing.FakeAppearanceRepository
import ua.nails.core.testing.FakeProfileRepository
import ua.nails.core.testing.FakeStaffRepository
import ua.nails.core.testing.FakeStatsRepository
import ua.nails.core.testing.FakeVoicePreferencesRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestStaff
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.NetworkStatus
import ua.nails.core.ui.tenant.LocalTenantUi

/** «Режим роботи», «Майстри» and «Майстер» on the real screens (Robolectric SDK 36). */
@RunWith(RobolectricTestRunner::class)
class StudioSettingsUiTest {
    @get:Rule(order = 0)
    val main = MainDispatcherRule()

    @get:Rule(order = 1)
    val compose = createComposeRule()

    private val soloOwner = TenantUi(TenantMode.Solo, MembershipRole.Owner, "s1")
    private val studioOwner = TenantUi(TenantMode.Studio, MembershipRole.Owner, "s1")
    private val studioMaster = TenantUi(TenantMode.Studio, MembershipRole.Master, "s2")

    private fun settings(tenantUi: TenantUi, online: Boolean = true, onMode: (TenantMode) -> Unit = {}, onOpenStaff: () -> Unit = {}) {
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalTenantUi provides tenantUi, LocalNetworkStatus provides NetworkStatus(online)) {
                    SettingsScreen(state = SettingsUiState(Appearance()), onMode = onMode, onOpenStaff = onOpenStaff)
                }
            }
        }
    }

    @Test
    fun theSoloOwnerSeesTheModeAndChoosesStudio() {
        var chosen: TenantMode? = null
        settings(soloOwner, onMode = { chosen = it })

        compose.onNodeWithTag(TAG_SETTINGS_LIST).performScrollToNode(hasTestTag(TAG_TENANT_MODE_PREFIX + "studio"))
        compose.onNodeWithTag(TAG_TENANT_MODE_PREFIX + "solo").assertIsSelected()
        compose.onNodeWithTag(TAG_TENANT_MODE_PREFIX + "studio").assertIsNotSelected().performClick()
        // «Майстри» — only in a studio.
        compose.onNodeWithTag(TAG_SETTINGS_STAFF).assertDoesNotExist()

        assertEquals(TenantMode.Studio, chosen)
    }

    @Test
    fun theStudioOwnerOpensTheMasters() {
        var opened = false
        settings(studioOwner, onOpenStaff = { opened = true })

        compose.onNodeWithTag(TAG_SETTINGS_LIST).performScrollToNode(hasTestTag(TAG_SETTINGS_STAFF))
        compose.onNodeWithTag(TAG_TENANT_MODE_PREFIX + "studio").assertIsSelected()
        compose.onNodeWithTag(TAG_SETTINGS_STAFF).performClick()

        assertEquals(true, opened)
    }

    @Test
    fun aStudioMasterSeesNeitherTheModeNorTheMasters() {
        settings(studioMaster)

        compose.onNodeWithTag(TAG_TENANT_MODE_PREFIX + "solo").assertDoesNotExist()
        compose.onNodeWithTag(TAG_SETTINGS_STAFF).assertDoesNotExist()
    }

    @Test
    fun offlineTheModeCannotBeChanged() {
        settings(studioOwner, online = false)

        compose.onNodeWithTag(TAG_SETTINGS_LIST).performScrollToNode(hasTestTag(TAG_TENANT_MODE_PREFIX + "solo"))
        compose.onNodeWithTag(TAG_TENANT_MODE_PREFIX + "solo").assertIsNotEnabled()
    }

    @Test
    fun theModeChangedOnTheServerIsAnnounced() = runTest {
        val vm = SettingsViewModel(FakeAppearanceRepository(), FakeVoicePreferencesRepository(), FakeStatsRepository(), FakeProfileRepository())
        compose.setContent {
            val state by vm.state.collectAsState()
            NailsTheme {
                CompositionLocalProvider(LocalTenantUi provides soloOwner) { SettingsScreen(state = state, effects = vm.effects, onMode = vm::selectMode) }
            }
        }

        compose.onNodeWithTag(TAG_SETTINGS_LIST).performScrollToNode(hasTestTag(TAG_TENANT_MODE_PREFIX + "studio"))
        compose.onNodeWithTag(TAG_TENANT_MODE_PREFIX + "studio").performClick()

        compose.waitUntil { compose.onAllNodes(hasText("Режим роботи: студія")).fetchSemanticsNodes().isNotEmpty() }
    }

    @Test
    fun theMastersListShowsWhatIsOffAndMovesAMasterUp() = runTest {
        val repository = FakeStaffRepository(listOf(TestStaff.owner(), TestStaff.master().copy(isBookable = false, hasAccount = false)))
        val vm = StaffListViewModel(repository)
        vm.onVisible()
        compose.setContent {
            val state by vm.state.collectAsState()
            NailsTheme { CompositionLocalProvider(LocalTenantUi provides studioOwner) { StaffListScreen(state = state, onMove = vm::move) } }
        }

        compose.onNodeWithText("Без онлайн-запису · Без входу в застосунок").assertExists()
        compose.onNodeWithTag(TAG_STAFF_UP_PREFIX + "s1").assertIsNotEnabled()
        compose.onNodeWithTag(TAG_STAFF_UP_PREFIX + "s2").assertIsEnabled().performClick()
        compose.waitForIdle()

        assertEquals(StaffChanges(position = 0), repository.updates.first().third)
    }

    @Test
    fun offlineTheMastersCannotBeReordered() {
        val vm = StaffListViewModel(FakeStaffRepository())
        vm.onVisible()
        compose.setContent {
            val state by vm.state.collectAsState()
            NailsTheme {
                CompositionLocalProvider(LocalTenantUi provides studioOwner, LocalNetworkStatus provides NetworkStatus(isOnline = false)) {
                    StaffListScreen(state = state)
                }
            }
        }

        compose.onNodeWithTag(TAG_STAFF_DOWN_PREFIX + "s1").assertIsNotEnabled()
    }

    @Test
    fun theMasterFormRefusesAWrongColorAndSavesAFixedOne() = runTest {
        val repository = FakeStaffRepository()
        val vm = StaffEditViewModel("s2", repository)
        compose.setContent {
            val state by vm.state.collectAsState()
            NailsTheme {
                CompositionLocalProvider(LocalTenantUi provides studioOwner) {
                    StaffEditScreen(state = state, effects = vm.effects, actions = StaffEditActions(onColor = vm::onColor, onSave = vm::save))
                }
            }
        }

        compose.onNodeWithTag(TAG_STAFF_COLOR).performTextReplacement("#2a62b")
        compose.onNodeWithText("Колір — # і шість символів 0–9 або a–f").assertExists()
        compose.onNodeWithTag(TAG_STAFF_SAVE).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_STAFF_COLOR).performTextReplacement("#2a62b8")
        compose.onNodeWithTag(TAG_STAFF_SAVE).assertIsEnabled().performClick()
        compose.waitForIdle()

        assertEquals(StaffChanges(color = Patch("#2a62b8")), repository.updates.single().third)
    }
}
