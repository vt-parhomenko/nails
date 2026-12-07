package ua.nails.feature.settings

import app.cash.turbine.test
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.data.PreparedPhoto
import ua.nails.core.model.LandingBlock
import ua.nails.core.model.LandingContactKind
import ua.nails.core.model.LandingPhotoSlot
import ua.nails.core.model.PhotoStatus
import ua.nails.core.model.TenantProfileChanges
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.Problem
import ua.nails.core.testing.FakeLandingRepository
import ua.nails.core.testing.FakePhotoPreparer
import ua.nails.core.testing.FakeProfileRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestLanding

@OptIn(ExperimentalCoroutinesApi::class)
class LandingViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val landings = FakeLandingRepository()
    private val profiles = FakeProfileRepository()
    private val photos = FakePhotoPreparer()

    private fun viewModel() = LandingViewModel(landings, profiles, photos)

    @Test
    fun editsStayLocalUntilSavedAndTheDraftIsSentWhole() = runTest {
        val vm = viewModel()
        assertEquals("demo", vm.state.value.slug)
        assertFalse(vm.state.value.hasUnsavedEdits)

        vm.onHeadline("Манікюр\nі педикюр")
        vm.onAccent("teal")
        vm.onBlock(LandingBlock.Portfolio, false)
        vm.onContactVisible(LandingContactKind.Viber, false)
        vm.moveContact(LandingContactKind.Instagram, -1)
        vm.moveService("s2", -1)
        vm.onServiceVisible("s1", false)
        assertTrue(vm.state.value.hasUnsavedEdits)
        assertTrue(landings.saved.isEmpty())

        vm.effects.test {
            vm.save()
            assertEquals(LandingEffect.Saved, awaitItem())
        }

        val sent = landings.saved.single()
        assertEquals("one line", "Манікюр і педикюр", sent.headline)
        assertEquals("teal", sent.accentColor)
        assertFalse(sent.isShown(LandingBlock.Portfolio))
        assertEquals(
            listOf(LandingContactKind.Phone, LandingContactKind.Instagram, LandingContactKind.Address, LandingContactKind.Telegram, LandingContactKind.Viber),
            sent.contacts.map { it.kind },
        )
        assertFalse(sent.contacts.last().visible)
        assertEquals(listOf("s2", "s1", "s3"), sent.services.map { it.serviceId })
        assertFalse(sent.services[1].visible)
        assertFalse("saved", vm.state.value.hasUnsavedEdits)
        assertTrue("the page does not change until published", vm.state.value.landing!!.hasUnpublishedChanges)
        assertEquals(0, landings.publishes)
    }

    @Test
    fun publishingSavesTheEditsFirst() = runTest {
        val vm = viewModel()
        vm.onAbout("Працюю з 2018 року.")

        vm.effects.test {
            vm.publish()
            assertEquals(LandingEffect.Published, awaitItem())
        }

        assertEquals("Працюю з 2018 року.", landings.saved.single().about)
        assertEquals(1, landings.publishes)
        assertFalse(vm.state.value.landing!!.hasUnpublishedChanges)
        assertFalse("published and saved: nothing to publish", vm.state.value.canPublish)
    }

    @Test
    fun aRefusedDraftIsNotPublishedAndShowsTheErrorsUnderTheFields() = runTest {
        landings.failNext = ApiError.Http(
            422,
            Problem(422, "validation_failed", "Перевірте введені дані.", null, fieldErrors = mapOf("accent_color" to listOf("Колір надто світлий"))),
        )
        val vm = viewModel()
        vm.onHeadline("Нове")

        vm.publish()

        assertEquals(0, landings.publishes)
        assertEquals("Колір надто світлий", vm.state.value.fieldErrors[LandingField.Accent])
        assertTrue("the edits stay", vm.state.value.hasUnsavedEdits)
        vm.onAccent("violet")
        assertNull(vm.state.value.fieldErrors[LandingField.Accent])
    }

    @Test
    fun aNewAddressGoesToTheProfileAndATakenOneShowsTheServersText() = runTest {
        profiles.nextUpdate = ApiResult.Failure(
            ApiError.Http(422, Problem(422, "validation_failed", "Перевірте введені дані.", null, fieldErrors = mapOf("slug" to listOf("Ця адреса вже зайнята. Оберіть іншу.")))),
        )
        val vm = viewModel()
        vm.onSlug("Demo Studio!")
        assertEquals("only what an address may hold", "demostudio", vm.state.value.slug)
        vm.onSlug("demo-studio")

        vm.saveSlug()
        assertEquals(TenantProfileChanges(slug = "demo-studio"), profiles.updates.single().second)
        assertEquals("Ця адреса вже зайнята. Оберіть іншу.", vm.state.value.fieldErrors[LandingField.Slug])

        vm.onSlug("olena-nails")
        vm.effects.test {
            vm.saveSlug()
            assertEquals(LandingEffect.SlugSaved, awaitItem())
        }
        assertEquals("olena-nails", vm.state.value.profile?.slug)
        assertFalse(vm.state.value.slugChanged)
    }

    @Test
    fun aPickedPhotoIsUploadedAndReReadWhileProcessing() = runTest {
        val vm = viewModel()
        vm.onVisible()

        vm.pickPhoto(LandingPhotoSlot.Hero, "content://media/picker/1")

        assertEquals(listOf("content://media/picker/1"), photos.uris)
        assertEquals(LandingPhotoSlot.Hero, landings.photos.single().first)
        assertEquals(PhotoStatus.Processing, vm.state.value.landing?.hero?.status)
        val loads = landings.landingLoads

        // The server finishes the variants: the next re-read shows the photo.
        landings.landing = landings.landing.copy(hero = TestLanding.readyPhoto("hero"))
        advanceTimeBy(3_001)
        runCurrent()
        assertEquals(loads + 1, landings.landingLoads)
        assertEquals(PhotoStatus.Ready, vm.state.value.landing?.hero?.status)

        advanceTimeBy(30_000)
        runCurrent()
        assertEquals("no more re-reads once ready", loads + 1, landings.landingLoads)
    }

    @Test
    fun photoEditsKeepUnsavedTextEdits() = runTest {
        val vm = viewModel()
        vm.onHeadline("Ще не збережено")

        vm.pickPhoto(LandingPhotoSlot.Avatar, "content://media/picker/2")

        assertEquals("Ще не збережено", vm.state.value.draft?.headline)
        assertTrue(vm.state.value.hasUnsavedEdits)
        vm.removePhoto(LandingPhotoSlot.Avatar)
        assertNull(vm.state.value.landing?.avatar)
        assertEquals(listOf(LandingPhotoSlot.Avatar), landings.removed)
    }

    @Test
    fun aTooSmallPhotoIsNotSent() = runTest {
        photos.result = PreparedPhoto.TooSmall
        val vm = viewModel()

        vm.effects.test {
            vm.pickPhoto(LandingPhotoSlot.Hero, "content://media/picker/3")
            assertEquals(LandingEffect.PhotoTooSmall, awaitItem())
        }
        assertTrue(landings.photos.isEmpty())
        assertTrue(vm.state.value.photoBusy.isEmpty())
    }

    @Test
    fun aNeverPublishedLandingCanBePublishedAsItIs() {
        landings.landing = TestLanding.landing(publishedAt = null)
        val vm = viewModel()

        assertTrue(vm.state.value.canPublish)
        vm.publish()
        assertTrue(landings.saved.isEmpty())
        assertEquals(1, landings.publishes)
    }
}
