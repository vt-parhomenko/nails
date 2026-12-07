package ua.nails.feature.clients

import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.JsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.model.Client
import ua.nails.core.model.ClientChanges
import ua.nails.core.model.NewClient
import ua.nails.core.network.ApiError
import ua.nails.core.network.Problem
import ua.nails.core.network.ProblemCode
import ua.nails.core.testing.FakeClientsRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.ui.error.UserError

class ClientFormViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val clients = FakeClientsRepository()

    private fun existing() = Client(id = "c1", displayName = "Олена", phone = "+380671234567", notes = "Алергія на гель", version = 4)

    @Test
    fun newClientWithTheNameFromTheSearchAndAPhoneInAnyForm() = runTest(main.dispatcher) {
        val vm = ClientFormViewModel(ClientFormKey(name = "Лєна"), clients)
        assertEquals("Лєна", vm.state.value.name)
        assertTrue(vm.state.value.canSave)

        vm.onPhoneChange("067 12")
        assertFalse("a started number blocks saving", vm.state.value.canSave)
        vm.onPhoneChange("+38 (067) 123-45-67")
        vm.onNotesChange("  ")
        vm.save()

        assertEquals(NewClient("Лєна", "+380671234567", null), clients.created.single())
        assertEquals(ClientFormEffect.Saved("new-1", isNew = true), vm.effects.first())
    }

    @Test
    fun editSendsOnlyWhatChangedWithTheVersion() = runTest(main.dispatcher) {
        clients.add(existing())
        val vm = ClientFormViewModel(ClientFormKey(clientId = "c1"), clients)
        assertEquals("671234567", vm.state.value.phone)
        assertFalse("nothing changed yet", vm.state.value.canSave)

        vm.onNotesChange("Алергія на гель, любить нюд")
        vm.onPhoneChange("")
        vm.save()

        val (id, version, changes) = clients.updates.single()
        assertEquals("c1", id)
        assertEquals(4L, version)
        assertEquals(ClientChanges(phone = "", notes = "Алергія на гель, любить нюд"), changes)
        assertEquals(ClientFormEffect.Saved("c1", isNew = false), vm.effects.first())
    }

    @Test
    fun phoneOfAnotherClientIsShownUnderThePhone() = runTest(main.dispatcher) {
        val vm = ClientFormViewModel(ClientFormKey(name = "Олена"), clients)
        val text = "Цей номер уже має інший клієнт. Знайдіть його в пошуку або об'єднайте клієнтів."
        clients.nextFailure = ApiError.Http(
            422,
            Problem(422, ProblemCode.VALIDATION_FAILED, null, null, mapOf("phone" to listOf(text)), JsonObject(emptyMap())),
        )
        vm.onPhoneChange("0671234567")

        vm.save()

        assertEquals(mapOf(ClientField.Phone to text), vm.state.value.fieldErrors)
        vm.onPhoneChange("0671234568")
        assertTrue("typing clears the error", vm.state.value.fieldErrors.isEmpty())
    }

    @Test
    fun staleCardIsReReadAndTheMastersEditsStay() = runTest(main.dispatcher) {
        clients.add(existing())
        val vm = ClientFormViewModel(ClientFormKey(clientId = "c1"), clients)
        vm.onNameChange("Олена Петренко")
        // Meanwhile someone else changed the notes.
        clients.add(existing().copy(notes = "Нова нотатка", version = 5))
        clients.nextFailure = ApiError.Http(412, Problem(412, ProblemCode.VERSION_MISMATCH, null, null))

        vm.save()

        assertEquals(ClientFormEffect.ShowError(UserError.Stale), vm.effects.first())
        val state = vm.state.value
        assertEquals("Олена Петренко", state.name)
        assertEquals("Нова нотатка", state.notes)
        assertEquals(5L, state.base?.version)
        assertEquals(ClientChanges(displayName = "Олена Петренко"), state.changes)
    }
}
