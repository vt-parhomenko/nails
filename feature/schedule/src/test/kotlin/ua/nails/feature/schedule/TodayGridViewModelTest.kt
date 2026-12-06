package ua.nails.feature.schedule

import java.io.IOException
import java.time.Clock
import java.time.Instant
import java.time.ZoneOffset
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.ExperimentalCoroutinesApi
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.data.refresh.RefreshReason
import ua.nails.core.data.refresh.RefreshScope
import ua.nails.core.data.refresh.RefreshSignal
import ua.nails.core.model.DayView
import ua.nails.core.model.GridTile
import ua.nails.core.model.Money
import ua.nails.core.model.SeatState
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.Session
import ua.nails.core.network.ApiError
import ua.nails.core.network.Problem
import ua.nails.core.testing.FakeAppointmentsRepository
import ua.nails.core.testing.FakeCalendarRepository
import ua.nails.core.testing.FakeCalendarSlotsRepository
import ua.nails.core.testing.FakeRefreshCoordinator
import ua.nails.core.testing.FakeSchedulePreferencesRepository
import ua.nails.core.testing.FakeServicesRepository
import ua.nails.core.testing.FakeSessionRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestDemoDay
import ua.nails.core.testing.TestDemoDay.only

/**
 * The day grid of «Сьогодні» (plan 1.4.13) over the demo account's real answers: the slots of the shown day are read
 * with the calendar, re-read when the versions differ, on events and with time; offline the grid stays without states.
 */
@OptIn(ExperimentalCoroutinesApi::class)
class TodayGridViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    // 2026-12-07 01:14 in Kyiv: when the answers were recorded.
    private val clock = Clock.fixed(Instant.parse("2026-12-06T23:14:00Z"), ZoneOffset.UTC)
    private val date = TestDemoDay.GRID_DAY
    private val sessions = FakeSessionRepository(Session("Демо", "Демо-майстер", TestDemoDay.KYIV))
    private val calendar = FakeCalendarRepository(now = { clock.instant() })
    private val slots = FakeCalendarSlotsRepository()
    private val preferences = FakeSchedulePreferencesRepository()
    private val refreshes = FakeRefreshCoordinator()
    private val services = FakeServicesRepository(
        listOf(
            service("express", "Експрес-манікюр", 45),
            service("gel", "Манікюр із покриттям гель-лаком", 90),
            service("design", "Дизайн", 15, ServiceKind.Addon),
            service("old", "Стара послуга", 60, active = false),
        ),
    )

    private fun service(id: String, name: String, minutes: Int, kind: ServiceKind = ServiceKind.Main, active: Boolean = true) =
        Service(id, kind, name, minutes, Money(40_000, "UAH"), priceIsFrom = false, isActive = active, position = 0, addonIds = emptyList())

    private fun viewModel() =
        TodayViewModel(date, sessions, calendar, FakeAppointmentsRepository(), refreshes, clock, slots, services, preferences)

    private fun TodayViewModel.grid(): DayGrid = requireNotNull(state.value.day(date).grid)

    private fun seed() {
        calendar.server = TestDemoDay.calendar
        slots.server = mapOf(date to TestDemoDay.slots.only(date))
    }

    @Test
    fun theShownDayReadsItsSlotsAndTellsWhatClientsCanBook() {
        seed()
        val vm = viewModel()
        vm.onDayShown(date)

        assertEquals(listOf(date to null), slots.calls)
        val grid = vm.grid()
        val master = grid.single!!
        assertEquals(SlotsInfo.Known(TestDemoDay.slots.asOf), grid.slots)
        assertEquals("Експрес-манікюр", master.service?.name)
        assertEquals(9, grid.summary.appointments)
        assertEquals("the one free 45 minutes at 11:30 is open for clients", 1, grid.summary.openForClients)
        assertEquals(listOf("11:30"), master.grid.tiles.filterIsInstance<GridTile.Seat>().filter { it.state == SeatState.Open }.map { it.start.toLocalTime().toString() })
        assertEquals("15 minutes at 15:30 fit nothing", 1, master.grid.tiles.count { it is GridTile.Gap })
        assertEquals(1, master.grid.tiles.count { it is GridTile.Break })
        assertNull("the list view does not get a grid", vm.state.value.copy(dayView = DayView.List).day(date).grid)
    }

    @Test
    fun theListViewDoesNotReadSlotsAndTheChoiceIsStored() {
        seed()
        preferences.state.value = DayView.List
        val vm = viewModel()
        vm.onDayShown(date)
        vm.onVisible()
        assertTrue(slots.calls.isEmpty())

        vm.selectDayView(DayView.Grid)
        assertEquals(DayView.Grid, preferences.state.value)
        assertEquals(listOf(date to null), slots.calls)
        assertEquals(1, vm.grid().summary.openForClients)
        assertEquals("services to choose from: active main ones", listOf("express", "gel"), vm.state.value.slotServices.map { it.id })
    }

    @Test
    fun anOwnChangeMakesTheCalendarNewerAndTheSlotsAreReadAgain() {
        seed()
        val vm = viewModel()
        vm.onDayShown(date)
        assertEquals(1, slots.calls.size)

        // AppointmentsRepository re-reads the changed day: the cache gets a newer version.
        val changed = TestDemoDay.calendar.getValue(date).copy(calendarVersion = 24)
        calendar.seed(changed)
        assertEquals("slots read again for the newer calendar", 2, slots.calls.size)

        // The server still answers version 23: no endless re-reading.
        calendar.seed(changed)
        assertEquals(2, slots.calls.size)
    }

    @Test
    fun newerSlotsMakeTheCalendarReadAgainOnce() {
        seed()
        slots.server = mapOf(date to TestDemoDay.slots.only(date).copy(calendarVersion = 30))
        val vm = viewModel()
        vm.onDayShown(date)

        assertEquals("first load and one more for the newer slots", listOf(date..date, date..date), calendar.refreshCalls)
        assertEquals(2, slots.calls.size)
        vm.onDayShown(date)
        assertEquals(2, calendar.refreshCalls.size)
    }

    @Test
    fun anEventReadsTheCalendarAndTheSlotsOfTheShownDay() {
        seed()
        val vm = viewModel()
        vm.onDayShown(date)
        vm.onVisible()
        val before = slots.calls.size

        refreshes.emit(RefreshSignal(RefreshReason.Realtime, RefreshScope.Calendar(date, date)))
        assertEquals(before + 1, slots.calls.size)
        assertEquals(date..date, calendar.refreshCalls.last())
    }

    @Test
    fun offlineTheGridComesFromTheCacheWithoutStates() {
        calendar.seed(TestDemoDay.calendar.getValue(date))
        calendar.failure = ApiError.Network(IOException("offline"))
        slots.failure = ApiError.Network(IOException("offline"))
        val vm = viewModel()
        vm.onDayShown(date)

        val grid = vm.grid()
        assertEquals(SlotsInfo.Offline, grid.slots)
        assertNull(grid.summary.openForClients)
        val seats = grid.single!!.grid.tiles.filterIsInstance<GridTile.Seat>()
        assertEquals("cut from the free time with the default cell", listOf("11:30"), seats.map { it.start.toLocalTime().toString() })
        assertTrue(seats.all { it.state == SeatState.Unknown })
    }

    @Test
    fun theLastStepStaysWhenTheConnectionGoes() {
        calendar.server = TestDemoDay.calendar
        slots.server = mapOf(TestDemoDay.QUIET_DAY to TestDemoDay.slots.only(TestDemoDay.QUIET_DAY))
        val vm = viewModel()
        vm.onDayShown(TestDemoDay.QUIET_DAY)
        assertEquals(mapOf(TestDemoDay.STAFF_ID to KnownStep(45, 45)), vm.state.value.knownSteps)

        slots.failure = ApiError.Network(IOException("offline"))
        vm.onDayShown(date)
        assertEquals("cells of the known step", 45, vm.grid().single!!.grid.cellMinutes)
    }

    @Test
    fun anotherServiceIsAskedForEveryMasterAndARejectedOneFallsBack() {
        seed()
        val vm = viewModel()
        vm.onDayShown(date)

        slots.server = mapOf(date to TestDemoDay.slots.only(date).copy(serviceId = "gel"))
        vm.selectSlotService("gel")
        assertEquals(date to "gel", slots.calls.last())
        assertEquals("gel", vm.grid().chosenServiceId)

        slots.failure = ApiError.Http(422, Problem(422, "validation_failed", "Перевірте введені дані.", null, mapOf("service" to listOf("Немає такої послуги."))))
        vm.selectSlotService("old")
        slots.failure = null
        assertNull(vm.state.value.slotServiceId)
        assertEquals(listOf(date to "old", date to null), slots.calls.takeLast(2))
    }

    @Test
    fun oldSlotsOfTheShownDayAreReadAgainWithTime() {
        seed()
        slots.server = mapOf(date to TestDemoDay.slots.only(date).copy(asOf = TestDemoDay.slots.asOf.minusMinutes(11)))
        val pending = CompletableDeferred<Unit>()
        val vm = viewModel()
        vm.onDayShown(date)
        vm.onVisible()
        val before = slots.calls.size

        slots.pending = pending
        main.dispatcher.scheduler.advanceTimeBy(TodayViewModel.NOW_TICK_MS + 1)
        assertEquals(before + 1, slots.calls.size)
        pending.complete(Unit)
        vm.onHidden()
    }
}
