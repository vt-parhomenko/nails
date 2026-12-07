package ua.nails.feature.clients

import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.JsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Rule
import org.junit.Test
import ua.nails.core.model.Client
import ua.nails.core.network.ApiError
import ua.nails.core.network.Problem
import ua.nails.core.network.ProblemCode
import ua.nails.core.testing.FakeClientsRepository
import ua.nails.core.testing.MainDispatcherRule

class ClientMergeViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val clients = FakeClientsRepository()

    private fun add(id: String, name: String, phone: String? = null) =
        clients.add(Client(id = id, displayName = name, phone = phone, notes = null, version = 1))

    @Test
    fun candidatesStartWithTheFirstWordOfTheNameWithoutTheCardItself() {
        add("c1", "Олена Петренко", "+380671234567")
        add("c2", "Олена")
        add("c3", "Ірина")
        val vm = ClientMergeViewModel("c1", clients)

        assertEquals("Олена", vm.state.value.query)
        assertEquals(listOf("c2"), vm.state.value.results.map { it.id })
    }

    @Test
    fun confirmedMergeMovesTheChosenClientIntoTheCard() = runTest(main.dispatcher) {
        add("c1", "Олена Петренко")
        add("c2", "Олена", "+380671234567")
        val vm = ClientMergeViewModel("c1", clients)

        vm.select(vm.state.value.results.single())
        vm.confirm()

        assertEquals("c2" to "c1", clients.mergeCalls.single())
        assertEquals(ClientMergeEffect.Merged("c1"), vm.effects.first())
        assertNull(vm.state.value.selected)
        assertEquals("the phone came from the merged client", "+380671234567", clients.byId.getValue("c1").phone)
    }

    @Test
    fun refusalShowsTheServerTextAndRefreshesCandidates() = runTest(main.dispatcher) {
        add("c1", "Олена Петренко")
        add("c2", "Олена")
        val vm = ClientMergeViewModel("c1", clients)
        val text = "Цього клієнта вже об'єднано з іншим або видалено."
        clients.nextFailure = ApiError.Http(
            422,
            Problem(422, ProblemCode.VALIDATION_FAILED, null, null, mapOf("from_client_id" to listOf(text)), JsonObject(emptyMap())),
        )
        val searches = clients.listCalls.size

        vm.select(vm.state.value.results.single())
        vm.confirm()

        assertEquals(ClientMergeEffect.ShowText(text), vm.effects.first())
        assertEquals(searches + 1, clients.listCalls.size)
    }
}
