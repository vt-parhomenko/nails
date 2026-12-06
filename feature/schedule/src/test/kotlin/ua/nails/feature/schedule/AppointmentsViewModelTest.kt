package ua.nails.feature.schedule

import java.io.IOException
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneOffset
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentItem
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.Session
import ua.nails.core.network.ApiError
import ua.nails.core.testing.FakeAppointmentsRepository
import ua.nails.core.testing.FakeRefreshCoordinator
import ua.nails.core.testing.FakeSessionRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.format.parseHryvnias

class AppointmentsViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    // 2026-12-07 12:00 in Kyiv.
    private val clock = Clock.fixed(Instant.parse("2026-12-07T10:00:00Z"), ZoneOffset.UTC)
    private val today = LocalDate.of(2026, 12, 7)
    private val sessions = FakeSessionRepository(Session("Олена", "Студія", KYIV))
    private val appointments = FakeAppointmentsRepository()
    private val refreshes = FakeRefreshCoordinator()

    private fun viewModel(filter: AppointmentsFilter = AppointmentsFilter.Upcoming) =
        AppointmentsViewModel(filter, sessions, appointments, refreshes, clock)

    private fun add(id: String, date: LocalDate, hour: Int, status: AppointmentStatus = AppointmentStatus.Confirmed, client: String = "Олена") {
        val start = date.atTime(hour, 0).atZone(KYIV).toOffsetDateTime()
        appointments.byId[id] = Appointment(
            id = id,
            status = status,
            startsAt = start,
            endsAt = start.plusHours(1),
            clientName = client,
            clientPhone = "+380671234567",
            items = listOf(AppointmentItem("svc", "Педикюр", ServiceKind.Main, 60, null)),
            totalPrice = null,
            clientComment = null,
            staffNote = null,
            staffId = "s1",
        )
    }

    @Test
    fun windowsStayWithinTheServerLimitAndFollowEachOther() {
        AppointmentsFilter.entries.forEach { filter ->
            var index = 0
            var previous: ClosedRange<LocalDate>? = null
            while (true) {
                val window = appointmentsWindow(filter, today, index) ?: break
                val days = window.endInclusive.toEpochDay() - window.start.toEpochDay() + 1
                assertTrue("$filter #$index: $days days", days in 1..366)
                previous?.let { before ->
                    val contiguous = if (filter == AppointmentsFilter.Upcoming) {
                        window.start == before.endInclusive.plusDays(1)
                    } else {
                        window.endInclusive == before.start.minusDays(1)
                    }
                    assertTrue("$filter #$index follows #${index - 1}", contiguous)
                }
                previous = window
                index++
            }
            assertTrue("$filter has at least one period", index >= 1)
        }
        assertEquals(today..today.plusDays(29), appointmentsWindow(AppointmentsFilter.Upcoming, today, 0))
        assertEquals(today.minusDays(29)..today, appointmentsWindow(AppointmentsFilter.Past, today, 0))
        assertEquals(today.minusDays(30)..today.plusDays(30), appointmentsWindow(AppointmentsFilter.Cancelled, today, 0))
        assertNull("pending fit in one request", appointmentsWindow(AppointmentsFilter.Pending, today, 1))
    }

    @Test
    fun searchLooksAtNamePhoneAndServices() {
        add("a1", today, 15)
        val appointment = appointments.byId.getValue("a1")

        assertTrue(appointment.matches(""))
        assertTrue(appointment.matches("оле"))
        assertTrue(appointment.matches("педик"))
        assertTrue(appointment.matches("4567"))
        assertTrue(appointment.matches("Олена педикюр"))
        assertFalse(appointment.matches("Ірина"))
        assertFalse("two digits are too few for a phone", appointment.matches("67"))
    }

    @Test
    fun upcomingShowsWhatHasNotEndedSoonestFirst() {
        add("later", today.plusDays(3), 10)
        add("earlier-today", today, 9)
        add("soon", today, 15)
        add("pending", today.plusDays(1), 10, AppointmentStatus.Pending)
        add("cancelled", today.plusDays(1), 12, AppointmentStatus.Cancelled)
        val vm = viewModel()

        vm.onVisible()

        assertEquals(listOf("soon", "pending", "later"), vm.state.value.visible.map { it.id })
        val call = appointments.listCalls.single()
        assertEquals(setOf(AppointmentStatus.Pending, AppointmentStatus.Confirmed), call.statuses)
        assertTrue(vm.state.value.canLoadMore)
    }

    @Test
    fun pastGoesBackInTimeNewestFirstAndLoadsEarlierOnRequest() {
        add("this-morning", today, 9)
        add("last-week", today.minusDays(7), 10, AppointmentStatus.Completed)
        add("two-months-ago", today.minusDays(45), 10, AppointmentStatus.NoShow)
        val vm = viewModel(AppointmentsFilter.Past)

        vm.onVisible()
        assertEquals(listOf("this-morning", "last-week"), vm.state.value.visible.map { it.id })

        vm.loadMore()
        assertEquals(listOf("this-morning", "last-week", "two-months-ago"), vm.state.value.visible.map { it.id })
        assertEquals(2, vm.state.value.windows)
    }

    @Test
    fun anotherFilterStartsOver() {
        add("pending", today.plusDays(1), 10, AppointmentStatus.Pending)
        add("cancelled", today.plusDays(1), 12, AppointmentStatus.Cancelled)
        val vm = viewModel()
        vm.onVisible()

        vm.selectFilter(AppointmentsFilter.Cancelled)

        assertEquals(listOf("cancelled"), vm.state.value.visible.map { it.id })
        assertEquals(setOf(AppointmentStatus.Cancelled, AppointmentStatus.Declined), appointments.listCalls.last().statuses)
    }

    @Test
    fun offlineTheListSaysSoAndRetries() {
        appointments.listFailure = ApiError.Network(IOException("offline"))
        val vm = viewModel()

        vm.onVisible()
        assertEquals(UserError.Network, vm.state.value.error)

        appointments.listFailure = null
        vm.reload()
        assertNull(vm.state.value.error)
    }

    @Test
    fun hryvniasAreParsedStrictly() {
        assertEquals(65_000L, parseHryvnias("650"))
        assertEquals(65_050L, parseHryvnias("650,50"))
        assertEquals(125_050L, parseHryvnias("1 250.5"))
        assertEquals(0L, parseHryvnias("0"))
        assertNull(parseHryvnias(""))
        assertNull(parseHryvnias("-5"))
        assertNull(parseHryvnias("6,505"))
        assertNull(parseHryvnias("abc"))
        assertNull("over the server limit", parseHryvnias("1000001"))
    }
}
