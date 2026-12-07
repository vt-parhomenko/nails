package ua.nails.feature.settings

import app.cash.turbine.test
import java.io.IOException
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.model.AddressPrecision
import ua.nails.core.model.Patch
import ua.nails.core.model.TenantContacts
import ua.nails.core.model.TenantProfileChanges
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.Problem
import ua.nails.core.testing.FakeProfileRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestLanding
import ua.nails.core.ui.error.UserError

class ProfileViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val repository = FakeProfileRepository()

    @Test
    fun theFormShowsTheProfileAndSavesNothingUntilSomethingChanges() {
        val vm = ProfileViewModel(repository)

        val state = vm.state.value
        assertFalse(state.isLoading)
        assertEquals("Демо-майстер", state.name)
        assertEquals("Київ", state.city)
        assertEquals("+380441234567", state.phone)
        assertEquals("demo.nails", state.instagram)
        assertEquals("", state.viber)
        assertTrue(state.changes.isEmpty)
        assertFalse(state.canSave)
    }

    @Test
    fun aSaveSendsOnlyWhatChangedAndAnEmptyFieldClearsIt() = runTest {
        val vm = ProfileViewModel(repository)
        vm.onAddress("вул. Сагайдачного, 10")
        vm.onPrecision(AddressPrecision.District)
        vm.onInstagram("  ")
        vm.onViber("+380671234567")

        vm.effects.test {
            vm.save()
            assertEquals(ProfileEffect.Saved, awaitItem())
        }

        val (version, changes) = repository.updates.single()
        assertEquals("If-Match is the version shown", 3L, version)
        assertEquals(
            TenantProfileChanges(
                address = Patch("вул. Сагайдачного, 10"),
                addressPrecision = AddressPrecision.District,
                instagramUsername = Patch(null),
                viberUrl = Patch("+380671234567"),
            ),
            changes,
        )
        // The answer of the server becomes the new base: nothing left to save.
        assertEquals(4L, vm.state.value.base?.version)
        assertTrue(vm.state.value.changes.isEmpty)
    }

    @Test
    fun refusedFieldsShowTheServersTextUnderThem() = runTest {
        repository.nextUpdate = ApiResult.Failure(
            ApiError.Http(
                422,
                Problem(
                    422,
                    "validation_failed",
                    "Перевірте введені дані.",
                    null,
                    fieldErrors = mapOf(
                        "contacts.instagram_username" to listOf("Вкажіть ім'я в Instagram…"),
                        "contacts.viber_url" to listOf("Вставте посилання з Viber…"),
                    ),
                ),
            ),
        )
        val vm = ProfileViewModel(repository)
        vm.onInstagram("https://instagram.com/p/abc/")
        vm.onViber("0441234567")

        vm.save()

        assertEquals(
            mapOf(ProfileField.Instagram to "Вкажіть ім'я в Instagram…", ProfileField.Viber to "Вставте посилання з Viber…"),
            vm.state.value.fieldErrors,
        )
        vm.onViber("+380671234567")
        assertNull("typing clears the error of its field", vm.state.value.fieldErrors[ProfileField.Viber])
    }

    @Test
    fun aChangeMeanwhileReloadsTheProfileAndKeepsWhatWasTyped() = runTest {
        repository.nextUpdate = ApiResult.Failure(ApiError.Http(412, Problem(412, "version_mismatch", "Дані вже змінилися.", null)))
        val vm = ProfileViewModel(repository)
        vm.onCity("Львів")
        // Someone changed the phone on another device.
        repository.profile = TestLanding.profile(contacts = TenantContacts(phonePublic = "+380442222222", instagramUsername = "demo.nails"), version = 4)

        vm.effects.test {
            vm.save()
            assertEquals(ProfileEffect.ShowError(UserError.Stale), awaitItem())
        }

        val state = vm.state.value
        assertEquals(4L, state.base?.version)
        assertEquals("the master's edit stays", "Львів", state.city)
        assertEquals("the untouched field shows the new value", "+380442222222", state.phone)
        assertEquals(TenantProfileChanges(city = Patch("Львів")), state.changes)
    }

    @Test
    fun aFailedLoadOffersARetry() {
        repository.loadFailure = ApiError.Network(IOException("offline"))
        val vm = ProfileViewModel(repository)
        assertEquals(UserError.Network, vm.state.value.loadError)

        repository.loadFailure = null
        vm.load()
        assertNull(vm.state.value.loadError)
        assertEquals("Демо-майстер", vm.state.value.name)
    }
}
