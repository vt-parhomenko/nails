package ua.nails.feature.clients

import java.io.IOException
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.data.refresh.RefreshReason
import ua.nails.core.data.refresh.RefreshScope
import ua.nails.core.data.refresh.RefreshSignal
import ua.nails.core.model.Client
import ua.nails.core.network.ApiError
import ua.nails.core.testing.FakeClientsRepository
import ua.nails.core.testing.FakeRefreshCoordinator
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.ui.error.UserError

class ClientsViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val clients = FakeClientsRepository()
    private val refreshes = FakeRefreshCoordinator()

    private fun viewModel() = ClientsViewModel(clients, refreshes)

    private fun add(id: String, name: String, blocked: Boolean = false, phone: String? = null) =
        clients.add(Client(id = id, displayName = name, phone = phone, notes = null, isBlocked = blocked, version = 1))

    private fun advancePastDebounce() {
        main.dispatcher.scheduler.advanceTimeBy(ClientsViewModel.SEARCH_DEBOUNCE_MS + 1)
        main.dispatcher.scheduler.runCurrent()
    }

    @Test
    fun listByNameLoadsWhenShownAndTheNextPageAtTheEnd() {
        clients.pageSize = 2
        add("c3", "Віра")
        add("c1", "Анна")
        add("c2", "Олена")
        val vm = viewModel()

        vm.onVisible()

        assertEquals(listOf("c1", "c3"), vm.state.value.clients.map { it.id })
        assertEquals("2", vm.state.value.nextCursor)
        vm.loadMore()
        assertEquals(listOf("c1", "c3", "c2"), vm.state.value.clients.map { it.id })
        assertNull(vm.state.value.nextCursor)
        assertEquals(listOf(null, "2"), clients.listCalls.map { it.cursor })
    }

    @Test
    fun returningToTheListReReadsAsMuchAsWasShown() {
        clients.pageSize = 2
        listOf("Анна", "Віра", "Ганна", "Дарина", "Олена").forEachIndexed { i, name -> add("c$i", name) }
        val vm = viewModel()
        vm.onVisible()
        vm.loadMore()
        vm.onHidden()
        clients.listCalls.clear()

        vm.onVisible()

        assertEquals("both shown pages again", listOf(null, "2"), clients.listCalls.map { it.cursor })
        assertEquals(4, vm.state.value.clients.size)
    }

    @Test
    fun searchGoesToTheServerAfterAPauseFromTwoLetters() {
        add("c1", "Олена Петренко")
        add("c2", "Ірина")
        val vm = viewModel()
        vm.onVisible()
        clients.listCalls.clear()

        vm.onQueryChange("О")
        advancePastDebounce()
        assertTrue("one letter is not a search: nothing asked again", clients.listCalls.isEmpty())

        vm.onQueryChange("Ол")
        vm.onQueryChange("Оле")
        advancePastDebounce()

        assertEquals(listOf(ClientsRequestCall("Оле", false)), clients.listCalls.map { ClientsRequestCall(it.query, it.blockedOnly) })
        assertEquals(listOf("c1"), vm.state.value.clients.map { it.id })
        assertTrue(vm.state.value.isSearch)
        assertNull("a search has one page", vm.state.value.nextCursor)

        vm.onQueryChange("")
        advancePastDebounce()
        assertEquals(2, vm.state.value.clients.size)
    }

    @Test
    fun blacklistFilterReplacesTheList() {
        add("c1", "Анна", blocked = true)
        add("c2", "Олена")
        val vm = viewModel()
        vm.onVisible()

        vm.selectFilter(ClientsFilter.Blocked)

        assertEquals(listOf("c1"), vm.state.value.clients.map { it.id })
        assertTrue(clients.listCalls.last().blockedOnly)
        assertEquals(ClientsRequest(ClientsFilter.Blocked, null), vm.state.value.shown)
    }

    @Test
    fun failureWithoutDataIsAnErrorStateAndWithDataASnackbar() {
        clients.listFailure = ApiError.Network(IOException("offline"))
        val vm = viewModel()

        vm.onVisible()
        assertEquals(UserError.Network, vm.state.value.error)
        assertFalse(vm.state.value.isLoading)

        clients.listFailure = null
        add("c1", "Анна")
        vm.reload()
        assertNull(vm.state.value.error)
        assertEquals(1, vm.state.value.clients.size)

        clients.listFailure = ApiError.Network(IOException("offline"))
        vm.reload()
        assertNull("the loaded list stays", vm.state.value.error)
        assertEquals(1, vm.state.value.clients.size)
    }

    @Test
    fun refreshSignalsReloadOnlyWhileShownAndOnlyForClientData() {
        add("c1", "Анна")
        val vm = viewModel()
        vm.onVisible()
        val calls = clients.listCalls.size

        refreshes.emit(RefreshSignal(RefreshReason.Realtime, RefreshScope.Conversations))
        assertEquals(calls, clients.listCalls.size)
        refreshes.emit(RefreshSignal(RefreshReason.Realtime, RefreshScope.Calendar(null, null)))
        assertEquals(calls + 1, clients.listCalls.size)

        vm.onHidden()
        refreshes.emit(RefreshSignal(RefreshReason.Foreground))
        assertEquals(calls + 1, clients.listCalls.size)
    }

    private data class ClientsRequestCall(val query: String?, val blockedOnly: Boolean)
}
