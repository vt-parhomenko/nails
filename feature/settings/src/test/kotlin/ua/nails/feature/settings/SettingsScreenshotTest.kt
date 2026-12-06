package ua.nails.feature.settings

import androidx.compose.ui.test.junit4.v2.createComposeRule
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import ua.nails.core.model.Appearance
import ua.nails.core.model.MembershipRole
import ua.nails.core.testing.TestLanding
import ua.nails.core.testing.TestStaff
import ua.nails.core.testing.assertDrawnInEveryScheme

/**
 * Screenshot tests of plan 1.4.12: «Ще» and «Налаштування» in every color scheme, light and dark; «Лендінг» and
 * «Профіль» of plan 1.4.5; «Майстри» and «Майстер».
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(qualifiers = SCREENSHOT_QUALIFIERS)
class SettingsScreenshotTest {
    @get:Rule
    val compose = createComposeRule()

    @Test
    fun more() = compose.assertDrawnInEveryScheme(name = "more") {
        MoreScreen(
            state = MoreUiState(
                tenantName = "Майстер Альфа",
                userName = "Олена",
                userPhone = "+380671234567",
                role = MembershipRole.Owner,
                versionName = "0.1.0",
                versionCode = 1,
            ),
            onSignOut = {},
        )
    }

    @Test
    fun settings() = compose.assertDrawnInEveryScheme(name = "settings", accent = { primary }) {
        SettingsScreen(state = SettingsUiState(Appearance()))
    }

    @Test
    fun staff() = compose.assertDrawnInEveryScheme(name = "staff") {
        StaffListScreen(state = StaffListUiState(isLoading = false, staff = listOf(TestStaff.owner(), TestStaff.master().copy(isBookable = false))))
    }

    @Test
    fun staffEdit() = compose.assertDrawnInEveryScheme(name = "staff-edit", accent = { primary }) {
        val master = TestStaff.master()
        StaffEditScreen(state = StaffEditUiState(base = master, isLoading = false, name = master.displayName, bio = master.bio.orEmpty(), color = "#2a62b8"))
    }

    @Test
    fun landing() = compose.assertDrawnInEveryScheme(name = "landing", accent = { primary }) {
        val landing = TestLanding.landing(unpublished = true)
        LandingScreen(state = LandingUiState(landing = landing, profile = TestLanding.profile(), draft = landing.draft, isLoading = false, slug = "demo"))
    }

    @Test
    fun profile() = compose.assertDrawnInEveryScheme(name = "profile", accent = { primary }) {
        ProfileScreen(
            state = ProfileUiState(
                base = TestLanding.profile(),
                isLoading = false,
                name = "Демо-майстер",
                city = "Київ",
                address = "вул. Хрещатик, 1",
                phone = "+380441234567",
                instagram = "olena.nails",
            ),
        )
    }
}

/** A common phone: 360 × 640 dp at xhdpi. */
internal const val SCREENSHOT_QUALIFIERS = "w360dp-h640dp-xhdpi"
