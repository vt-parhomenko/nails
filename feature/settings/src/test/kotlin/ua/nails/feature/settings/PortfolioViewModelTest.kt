package ua.nails.feature.settings

import app.cash.turbine.test
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.data.PreparedPhoto
import ua.nails.core.model.PhotoStatus
import ua.nails.core.model.PhotoUpload
import ua.nails.core.network.ApiError
import ua.nails.core.network.Problem
import ua.nails.core.testing.FakeLandingRepository
import ua.nails.core.testing.FakePhotoPreparer
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestLanding
import ua.nails.core.ui.error.UserError

@OptIn(ExperimentalCoroutinesApi::class)
class PortfolioViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val landings = FakeLandingRepository().apply {
        portfolio = mutableListOf(TestLanding.item("a", 0, "Френч"), TestLanding.item("b", 1))
    }
    private val photos = FakePhotoPreparer()

    @Test
    fun picksAreSentOneByOneAndTheUnfitOnesAreCounted() = runTest {
        val small = object : ua.nails.core.data.PhotoPreparer {
            override suspend fun prepare(uri: String): PreparedPhoto = when (uri) {
                "small" -> PreparedPhoto.TooSmall
                "broken" -> PreparedPhoto.Unreadable
                else -> PreparedPhoto.Ready(PhotoUpload(uri.encodeToByteArray(), "image/jpeg", "photo.jpg"))
            }
        }
        val vm = PortfolioViewModel(landings, small)
        val pending = CompletableDeferred<Unit>()
        landings.pendingUpload = pending

        vm.effects.test {
            vm.add(listOf("one", "small", "two", "broken"))
            assertEquals("the progress is shown", 0, vm.state.value.upload?.done)
            pending.complete(Unit)
            assertEquals(PortfolioEffect.Skipped(tooSmall = 1, unreadable = 1, overLimit = 0), awaitItem())
        }

        assertEquals(listOf("one", "two"), landings.added.map { it.first.bytes.decodeToString() })
        assertEquals(listOf("a", "b", "n1", "n2"), vm.state.value.items.map { it.id })
        assertNull(vm.state.value.upload)
    }

    @Test
    fun picksBeyondThirtyAreNotSent() = runTest {
        landings.portfolio = MutableList(29) { TestLanding.item("p$it", it) }
        val vm = PortfolioViewModel(landings, photos)

        vm.effects.test {
            vm.add(listOf("1", "2", "3"))
            assertEquals(PortfolioEffect.Skipped(0, 0, overLimit = 2), awaitItem())
        }
        assertEquals(1, landings.added.size)
        assertEquals(0, vm.state.value.freeSlots)
    }

    @Test
    fun newPhotosAreReReadWhileProcessing() = runTest {
        val vm = PortfolioViewModel(landings, photos)
        vm.onVisible()
        vm.add(listOf("content://media/picker/1"))
        assertEquals(PhotoStatus.Processing, vm.state.value.items.last().status)
        val loads = landings.portfolioLoads

        landings.portfolio = landings.portfolio.map { it.copy(status = PhotoStatus.Ready) }.toMutableList()
        advanceTimeBy(3_001)
        runCurrent()

        assertEquals(loads + 1, landings.portfolioLoads)
        assertTrue(vm.state.value.items.none { it.status == PhotoStatus.Processing })
    }

    @Test
    fun captionOrderAndDeletion() = runTest {
        val vm = PortfolioViewModel(landings, photos)

        vm.setCaption("b", "  Нюд ")
        assertEquals(Triple("b", 1L, "  Нюд "), landings.captions.single())
        vm.setCaption("a", "Френч")
        assertEquals("an unchanged caption is not sent", 1, landings.captions.size)

        vm.move("b", -1)
        assertEquals(listOf("b", "a"), landings.orders.single())
        assertEquals(listOf("b", "a"), vm.state.value.items.map { it.id })
        vm.move("b", -1)
        assertEquals("the first one cannot go higher", 1, landings.orders.size)

        vm.delete("a")
        assertEquals(listOf("b"), vm.state.value.items.map { it.id })
    }

    @Test
    fun aStaleCaptionReloadsAndAMissingPhotoCountsAsDeleted() = runTest {
        val vm = PortfolioViewModel(landings, photos)
        landings.failNext = ApiError.Http(412, Problem(412, "version_mismatch", "Дані вже змінилися.", null))
        val loads = landings.portfolioLoads

        vm.effects.test {
            vm.setCaption("a", "Інший")
            assertEquals(PortfolioEffect.ShowError(UserError.Stale), awaitItem())
        }
        assertEquals(loads + 1, landings.portfolioLoads)

        landings.failNext = ApiError.Http(404, Problem(404, "not_found", "Не знайдено.", null))
        vm.delete("b")
        assertEquals(listOf("a"), vm.state.value.items.map { it.id })
    }
}
