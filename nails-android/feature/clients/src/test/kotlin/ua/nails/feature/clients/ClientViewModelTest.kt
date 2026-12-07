package ua.nails.feature.clients

import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneOffset
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.JsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Client
import ua.nails.core.model.Session
import ua.nails.core.network.ApiError
import ua.nails.core.network.Problem
import ua.nails.core.network.ProblemCode
import ua.nails.core.testing.FakeClientsRepository
import ua.nails.core.testing.FakeRefreshCoordinator
import ua.nails.core.testing.FakeSessionRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.ui.error.UserError

class ClientViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val clock = Clock.fixed(Instant.parse("2026-12-07T10:00:00Z"), ZoneOffset.UTC)
    private val sessions = FakeSessionRepository(Session("Олена", "Студія", KYIV))
    private val clients = FakeClientsRepository()
    private val refreshes = FakeRefreshCoordinator()

    private fun viewModel(id: String = "c1") = ClientViewModel(id, sessions, clients, refreshes, clock)

    private fun client(id: String = "c1", name: String = "Олена", phone: String? = "+380671234567") =
        Client(id = id, displayName = name, phone = phone, notes = null, visitsCount = 2, version = 3)

    private fun appointment(id: String, daysAgo: Long) = Appointment(
        id = id,
        status = AppointmentStatus.Completed,
        startsAt = LocalDate.of(2026, 12, 7).minusDays(daysAgo).atTime(10, 0).atZone(KYIV).toOffsetDateTime(),
        endsAt = LocalDate.of(2026, 12, 7).minusDays(daysAgo).atTime(11, 0).atZone(KYIV).toOffsetDateTime(),
        clientName = "Олена",
        clientPhone = null,
        items = emptyList(),
        totalPrice = null,
        clientComment = null,
        staffNote = null,
    )

    @Test
    fun cardAndHistoryNewestFirstLoadWhenShown() {
        clients.add(client())
        clients.history["c1"] = (1L..25L).map { appointment("a$it", it) }
        val vm = viewModel()

        vm.onVisible()

        val state = vm.state.value
        assertEquals("Олена", state.client?.displayName)
        assertEquals(LocalDate.of(2026, 12, 7), state.today)
        assertEquals("a1", state.history.first().id)
        assertEquals(20, state.history.size)
        assertTrue(state.historyLoaded)
        vm.loadMoreHistory()
        assertEquals(25, vm.state.value.history.size)
        assertNull(vm.state.value.historyCursor)
    }

    @Test
    fun blockWithReasonThenUnblock() = runTest(main.dispatcher) {
        clients.add(client())
        val vm = viewModel()
        vm.onVisible()

        vm.block("  Не приходить  ")
        assertEquals("c1" to "  Не приходить  ", clients.blocks.single())
        assertTrue(vm.state.value.client!!.isBlocked)
        assertEquals(ClientEffect.ShowMessage(R.string.client_blocked_message), vm.effects.first())

        vm.unblock()
        assertFalse(vm.state.value.client!!.isBlocked)
        assertEquals(listOf("c1"), clients.unblocks)
        assertNull(vm.state.value.busy)
    }

    @Test
    fun forbiddenForAStudioMasterIsSaidPlainly() = runTest(main.dispatcher) {
        clients.add(client())
        val vm = viewModel()
        vm.onVisible()
        clients.nextFailure = ApiError.Http(403, Problem(403, ProblemCode.FORBIDDEN, null, null))

        vm.block(null)

        assertEquals(ClientEffect.ShowError(UserError.Forbidden), vm.effects.first())
        assertFalse(vm.state.value.client!!.isBlocked)
    }

    @Test
    fun mergedClientShowsAsGone() {
        val vm = viewModel("gone")

        vm.onVisible()

        assertTrue(vm.state.value.isGone)
    }

    @Test
    fun mergesDoneHereOfferRevertWhichBringsTheOtherClientBack() = runTest(main.dispatcher) {
        clients.add(client())
        clients.add(client("c2", "Лена", phone = null))
        clients.merge(clients.byId.getValue("c2"), "c1")
        clients.history["c1"] = listOf(appointment("a1", 1))
        val vm = viewModel()
        vm.onVisible()
        val merge = vm.state.value.merges.single()
        assertEquals("Лена", merge.fromName)

        vm.revertMerge(merge)

        assertEquals(listOf(merge.mergeId), clients.reverts)
        assertTrue(vm.state.value.merges.isEmpty())
        assertEquals(ClientEffect.ShowMessage(R.string.client_merge_reverted, "Лена"), vm.effects.first())
        assertTrue("the other client is back", clients.byId.containsKey("c2"))
    }

    @Test
    fun refusedRevertShowsTheServerTextAndKeepsTheRow() = runTest(main.dispatcher) {
        clients.add(client())
        clients.add(client("c2", "Лена", phone = null))
        clients.merge(clients.byId.getValue("c2"), "c1")
        val vm = viewModel()
        vm.onVisible()
        val text = "Номер клієнта, якого треба відокремити, тепер має інший клієнт."
        clients.nextFailure = ApiError.Http(
            422,
            Problem(422, ProblemCode.VALIDATION_FAILED, null, null, mapOf("merge" to listOf(text)), JsonObject(emptyMap())),
        )

        vm.revertMerge(vm.state.value.merges.single())

        assertEquals(ClientEffect.ShowText(text), vm.effects.first())
        assertEquals(1, vm.state.value.merges.size)
        vm.forgetMerge(vm.state.value.merges.single())
        assertTrue(vm.state.value.merges.isEmpty())
    }
}
