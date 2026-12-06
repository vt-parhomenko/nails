package ua.nails.feature.settings

import app.cash.turbine.test
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.model.Patch
import ua.nails.core.model.StaffChanges
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantProfileChanges
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.Problem
import ua.nails.core.testing.FakeAppearanceRepository
import ua.nails.core.testing.FakeProfileRepository
import ua.nails.core.testing.FakeStaffRepository
import ua.nails.core.testing.FakeStatsRepository
import ua.nails.core.testing.FakeVoicePreferencesRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestStaff
import ua.nails.core.ui.error.UserError

/**
 * «Режим роботи» solo / studio in «Налаштування», «Майстри» and «Майстер» (ТЗ «соло майстер / салон», architecture 10.4,
 * 10.8; acceptance of milestone 1.4: the API was there, the app had neither).
 */
class StudioSettingsViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val profiles = FakeProfileRepository()
    private val staff = FakeStaffRepository()

    private fun settings() = SettingsViewModel(FakeAppearanceRepository(), FakeVoicePreferencesRepository(), FakeStatsRepository(), profiles)

    private fun validation(field: String, text: String) =
        ApiResult.Failure(ApiError.Http(422, Problem(422, "validation_failed", "Перевірте введені дані.", null, fieldErrors = mapOf(field to listOf(text)))))

    private val stale = ApiError.Http(412, Problem(412, "version_mismatch", "Дані вже змінилися.", null))

    @Test
    fun theModeGoesToPatchTenantWithTheVersionJustRead() = runTest {
        val vm = settings()

        vm.effects.test {
            vm.selectMode(TenantMode.Studio)
            assertEquals(SettingsEffect.ModeChanged(TenantMode.Studio), awaitItem())
        }

        val (version, changes) = profiles.updates.single()
        assertEquals("If-Match is the version of the profile read just before", 3L, version)
        assertEquals(TenantProfileChanges(mode = TenantMode.Studio), changes)
        assertFalse(vm.state.value.isModeSaving)
    }

    @Test
    fun soloWithSeveralActiveMastersShowsTheServerText() = runTest {
        profiles.nextUpdate = validation("mode", "Режим «соло» не ввімкнути, поки активних майстрів більше одного.")
        val vm = settings()

        vm.effects.test {
            vm.selectMode(TenantMode.Solo)
            assertEquals(SettingsEffect.ShowText("Режим «соло» не ввімкнути, поки активних майстрів більше одного."), awaitItem())
        }
    }

    @Test
    fun aProfileChangedMeanwhileIsReadAgainAndTheModeSentOnceMore() = runTest {
        profiles.nextUpdate = ApiResult.Failure(stale)
        val vm = settings()

        vm.effects.test {
            vm.selectMode(TenantMode.Studio)
            assertEquals(SettingsEffect.ModeChanged(TenantMode.Studio), awaitItem())
        }

        assertEquals(2, profiles.updates.size)
        assertEquals(2, profiles.loads)
    }

    @Test
    fun theMastersComeInTheServerOrderAndOrderButtonsSendOnlyChangedPositions() = runTest {
        val vm = StaffListViewModel(staff)
        vm.onVisible()
        assertEquals(listOf("s1", "s2"), vm.state.value.staff.map { it.id })
        assertFalse(vm.state.value.isLoading)

        vm.move("s2", -1)

        assertEquals(
            listOf(
                Triple("s2", 3L, StaffChanges(position = 0)),
                Triple("s1", 1L, StaffChanges(position = 1)),
            ),
            staff.updates,
        )
        assertEquals("re-read after the change", listOf("s2", "s1"), vm.state.value.staff.map { it.id })
        assertFalse(vm.state.value.isReordering)
    }

    @Test
    fun aFailedReorderShowsTheErrorAndWhatTheServerHas() = runTest {
        val vm = StaffListViewModel(staff)
        vm.onVisible()

        vm.effects.test {
            staff.failNext = stale
            vm.move("s1", 1)
            assertEquals(StaffListEffect.ShowError(UserError.Stale), awaitItem())
        }

        assertEquals(listOf("s1", "s2"), vm.state.value.staff.map { it.id })
    }

    @Test
    fun theMasterFormSendsOnlyWhatChangedAndAnEmptyColorClearsIt() = runTest {
        val vm = StaffEditViewModel("s1", staff)
        assertEquals("Олена", vm.state.value.name)
        assertEquals("#7b5bd6", vm.state.value.color)
        assertFalse(vm.state.value.canSave)

        vm.onColor("")
        vm.onBookable(false)
        vm.onBio("  Френч і дизайн ")
        vm.effects.test {
            vm.save()
            assertEquals(StaffEditEffect.Saved, awaitItem())
        }

        val (id, version, changes) = staff.updates.single()
        assertEquals("s1", id)
        assertEquals(1L, version)
        assertEquals(StaffChanges(bio = Patch("Френч і дизайн"), color = Patch(null), isBookable = false), changes)
    }

    @Test
    fun aWrongColorCannotBeSaved() {
        val vm = StaffEditViewModel("s2", staff)

        vm.onColor("#12345")
        assertFalse(vm.state.value.colorIsValid)
        assertFalse(vm.state.value.canSave)

        vm.onColor("#2A62B8")
        assertTrue(vm.state.value.canSave)
        assertEquals("the server keeps colors in lower case", Patch("#2a62b8"), vm.state.value.changes.color)
    }

    @Test
    fun switchingOffYourselfShowsTheServerTextUnderTheSwitch() = runTest {
        staff.nextUpdate = validation("is_active", "Себе вимкнути не можна.")
        val vm = StaffEditViewModel("s1", staff)

        vm.onActive(false)
        vm.save()

        assertEquals(mapOf(StaffField.Active to "Себе вимкнути не можна."), vm.state.value.fieldErrors)
        vm.onActive(true)
        assertNull(vm.state.value.fieldErrors[StaffField.Active])
    }

    @Test
    fun aMasterChangedMeanwhileIsReadAgainAndTheOwnerEditsStay() = runTest {
        val vm = StaffEditViewModel("s2", staff)
        vm.onName("Ірина К.")
        staff.nextUpdate = ApiResult.Failure(stale)

        vm.effects.test {
            vm.save()
            assertEquals(StaffEditEffect.ShowError(UserError.Stale), awaitItem())
        }

        assertEquals("Ірина К.", vm.state.value.name)
        assertEquals(TestStaff.master().version, vm.state.value.base?.version)
    }

    @Test
    fun anUnknownMasterIsNotFound() {
        val vm = StaffEditViewModel("missing", staff)

        assertEquals(UserError.NotFound, vm.state.value.loadError)
    }
}
