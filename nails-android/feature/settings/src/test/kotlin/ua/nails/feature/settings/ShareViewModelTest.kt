package ua.nails.feature.settings

import android.net.Uri
import app.cash.turbine.test
import java.io.IOException
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.QrColors
import ua.nails.core.designsystem.theme.qrColors
import ua.nails.core.model.Appearance
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.model.TenantShare
import ua.nails.core.network.ApiError
import ua.nails.core.testing.FakeAppearanceRepository
import ua.nails.core.testing.FakeShareRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestShare
import ua.nails.core.ui.error.UserError

/** Robolectric only for `android.net.Uri`. */
@RunWith(RobolectricTestRunner::class)
class ShareViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val saver = FakeSaver()

    private fun viewModel(repository: FakeShareRepository, appearance: Appearance = Appearance()) =
        ShareViewModel(repository, FakeAppearanceRepository(appearance), saver)

    @Test
    fun opensWithTheStoredLinksAndRefreshesThem() = runTest {
        val repository = FakeShareRepository(TestShare.bare).apply { server = TestShare.full }
        val vm = viewModel(repository)

        vm.state.test {
            val state = expectMostRecentItem()
            assertEquals(TestShare.full, state.share)
            assertFalse(state.isRefreshing)
            assertNull(state.error)
            cancelAndIgnoreRemainingEvents()
        }
        assertEquals("every opening asks for fresh links", 1, repository.refreshCalls)
    }

    @Test
    fun offlineTheStoredLinksStayWithoutAnError() = runTest {
        val repository = FakeShareRepository(TestShare.full).apply { failure = ApiError.Network(IOException("offline")) }
        val vm = viewModel(repository)

        vm.state.test {
            val state = expectMostRecentItem()
            assertEquals(TestShare.full, state.share)
            assertNull("the sheet works offline, nothing to say", state.error)
            cancelAndIgnoreRemainingEvents()
        }
    }

    @Test
    fun neverLoadedAndOfflineSaysWhyAndRetries() = runTest {
        val repository = FakeShareRepository(null).apply { failure = ApiError.Network(IOException("offline")) }
        val vm = viewModel(repository)

        vm.state.test {
            assertEquals(UserError.Network, expectMostRecentItem().error)
            repository.failure = null
            repository.server = TestShare.full
            vm.refresh()
            val loaded = expectMostRecentItem()
            assertEquals(TestShare.full, loaded.share)
            assertNull(loaded.error)
            cancelAndIgnoreRemainingEvents()
        }
    }

    @Test
    fun savedPictureUsesTheColorsOfTheChosenScheme() = runTest {
        val vm = viewModel(FakeShareRepository(TestShare.full), Appearance(ColorSchemeName.Green))

        vm.effects.test {
            vm.state.test { cancelAndIgnoreRemainingEvents() }
            vm.saveQr()
            assertEquals(ShareEffect.QrSaved(saver.uri), awaitItem())
        }
        assertEquals(listOf(TestShare.full to qrColors(ColorSchemeName.Green)), saver.saved)
    }

    @Test
    fun failedSaveSaysSo() = runTest {
        saver.failure = IOException("disk full")
        val vm = viewModel(FakeShareRepository(TestShare.full))

        vm.effects.test {
            vm.state.test { cancelAndIgnoreRemainingEvents() }
            vm.saveQr()
            assertEquals(ShareEffect.QrNotSaved, awaitItem())
        }
        vm.state.test { assertFalse(expectMostRecentItem().isSavingQr) }
    }

    @Test
    fun nothingToSaveBeforeTheLinksAreKnown() = runTest {
        val repository = FakeShareRepository(null).apply { pending = CompletableDeferred() }
        val vm = viewModel(repository)

        vm.state.test {
            assertTrue(expectMostRecentItem().isRefreshing)
            vm.saveQr()
            cancelAndIgnoreRemainingEvents()
        }
        assertTrue(saver.saved.isEmpty())
    }

    private class FakeSaver : QrPictureSaver {
        val uri: Uri = Uri.parse("content://media/external/images/media/7")
        val saved = mutableListOf<Pair<TenantShare, QrColors>>()
        var failure: IOException? = null

        override suspend fun save(share: TenantShare, colors: QrColors): Uri {
            failure?.let { throw it }
            saved += share to colors
            return uri
        }
    }
}
