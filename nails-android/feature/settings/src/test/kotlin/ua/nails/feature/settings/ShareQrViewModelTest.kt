package ua.nails.feature.settings

import app.cash.turbine.test
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Rule
import org.junit.Test
import ua.nails.core.designsystem.theme.qrColors
import ua.nails.core.model.Appearance
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.testing.FakeAppearanceRepository
import ua.nails.core.testing.FakeShareRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestShare

/** The full-screen QR (plan 1.4.10): the stored links, no request, and the colors of the scheme chosen now. */
class ShareQrViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    @Test
    fun showsTheStoredLinksWithoutAskingTheServer() = runTest {
        val share = FakeShareRepository(TestShare.full)
        val vm = ShareQrViewModel(share, FakeAppearanceRepository())

        vm.state.test {
            val state = expectMostRecentItem()
            assertEquals(TestShare.full, state.share)
            assertEquals(qrColors(ColorSchemeName.Violet), state.colors)
        }
        assertEquals("the sheet has just refreshed them", 0, share.refreshCalls)
    }

    @Test
    fun anotherSchemeRecolorsTheCodeAndNoLinksMeansNothingToShow() = runTest {
        val appearance = FakeAppearanceRepository(Appearance(colorScheme = ColorSchemeName.Violet))
        val share = FakeShareRepository(null)
        val vm = ShareQrViewModel(share, appearance)

        vm.state.test {
            assertNull(expectMostRecentItem().share)

            share.stored.value = TestShare.bare
            appearance.setColorScheme(ColorSchemeName.Green)
            val state = expectMostRecentItem()
            assertEquals(TestShare.bare, state.share)
            assertEquals(qrColors(ColorSchemeName.Green), state.colors)
        }
    }
}
