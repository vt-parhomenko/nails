package ua.nails.feature.schedule

import app.cash.turbine.test
import java.io.IOException
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.LocalTime
import java.time.OffsetDateTime
import java.time.ZoneOffset
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentItem
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.AvailabilityDay
import ua.nails.core.model.ClientChoice
import ua.nails.core.model.ClientSummary
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Money
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.Session
import ua.nails.core.model.Slot
import ua.nails.core.model.StaffAvailability
import ua.nails.core.model.StaffMember
import ua.nails.core.model.StaffOffer
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.Problem
import ua.nails.core.network.ProblemCode
import ua.nails.core.testing.FakeAppointmentsRepository
import ua.nails.core.testing.FakeAvailabilityRepository
import ua.nails.core.testing.FakeClientsRepository
import ua.nails.core.testing.FakeServicesRepository
import ua.nails.core.testing.FakeSessionRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.navigation.AppointmentFormKey

@OptIn(ExperimentalCoroutinesApi::class)
class AppointmentFormViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    // 2026-12-07 10:00 in Kyiv.
    private val clock = Clock.fixed(Instant.parse("2026-12-07T08:00:00Z"), ZoneOffset.UTC)
    private val today = LocalDate.of(2026, 12, 7)
    private val sessions = FakeSessionRepository(Session("Олена", "Студія", KYIV, tenantUi = TenantUi(ownStaffId = "s1")))
    private val appointments = FakeAppointmentsRepository()
    private val services = FakeServicesRepository(
        listOf(
            service("manicure", addons = listOf("design")),
            service("pedicure"),
            service("design", kind = ServiceKind.Addon),
            service("old", active = false),
        ),
    )
    private val clients = FakeClientsRepository(listOf(ClientSummary("c1", "Олена", "+380671234567", isBlocked = false, visitsCount = 3)))
    private val availability = FakeAvailabilityRepository { request -> ApiResult.Success(slotsFor(request.from)) }
    private var keys = 0

    private fun service(id: String, kind: ServiceKind = ServiceKind.Main, active: Boolean = true, addons: List<String> = emptyList()) =
        Service(id, kind, id, 60, Money(50_000, "UAH"), priceIsFrom = false, isActive = active, position = 0, addonIds = addons)

    private fun at(date: LocalDate, hour: Int, minute: Int = 0) = date.atTime(hour, minute).atZone(KYIV).toOffsetDateTime()

    private fun slotsFor(date: LocalDate) = StaffAvailability(
        serviceId = "manicure",
        staffId = "s1",
        timeZone = KYIV,
        offers = listOf(StaffOffer("s1", 75, Money(55_000, "UAH"))),
        days = listOf(
            AvailabilityDay(
                date,
                listOf(
                    Slot(at(date, 9), at(date, 10), recommended = false, staffIds = listOf("s1")),
                    Slot(at(date, 11), at(date, 12), recommended = true, staffIds = listOf("s1")),
                    Slot(at(date, 14), at(date, 15), recommended = false, staffIds = listOf("s1")),
                ),
            ),
        ),
    )

    private fun viewModel(key: AppointmentFormKey = AppointmentFormKey()) =
        AppointmentFormViewModel(key, sessions, appointments, services, clients, availability, clock).also { vm ->
            vm.newIdempotencyKey = { "key-${++keys}" }
        }

    private fun AppointmentFormViewModel.fillNew(time: LocalTime = LocalTime.of(11, 0)) {
        onClientQueryChange("Лена")
        useNewClient()
        selectService("manicure")
        selectTime(time)
    }

    @Test
    fun prefilledFromTheTappedFreeTime() {
        val vm = viewModel(AppointmentFormKey(date = "2026-12-08", time = "11:00", staffId = "s1"))

        val state = vm.state.value
        assertEquals(LocalDate.of(2026, 12, 8), state.date)
        assertEquals(LocalTime.of(11, 0), state.time)
        assertNull("a solo master never sends staff_id", state.staffId)
        assertEquals("only active main services and combos", listOf("manicure", "pedicure"), state.bookableServices.map { it.id })
        assertEquals(SlotsState.Idle, state.slots)
    }

    @Test
    fun slotsOfTheChosenDayHideStartedOnesAndKnowTheOffer() {
        val vm = viewModel()

        vm.selectService("manicure")

        val state = vm.state.value
        assertEquals(listOf(today), availability.calls.map { it.from })
        assertEquals("09:00 has started already", listOf("11:00", "14:00"), state.visibleSlots.map { it.start.toLocalTime().toString() })
        assertEquals(75, (state.slots as SlotsState.Loaded).offer?.durationMin)
        assertEquals(listOf("design"), state.addons.map { it.id })

        vm.toggleAddon("design")
        vm.selectDate(today.plusDays(1))
        assertEquals(listOf("design"), availability.calls.last().addonIds)
        assertEquals(today.plusDays(1), availability.calls.last().from)
        assertNull("a new appointment excludes nothing", availability.calls.last().excludeAppointmentId)
    }

    @Test
    fun timeOutsideTheWindowsIsWarned() {
        val vm = viewModel()
        vm.selectService("manicure")

        vm.selectTime(LocalTime.of(11, 0))
        assertFalse(vm.state.value.isTimeOutsideWindows)
        vm.selectTime(LocalTime.of(12, 30))
        assertTrue(vm.state.value.isTimeOutsideWindows)
    }

    @Test
    fun clientSearchAfterAPause() {
        val vm = viewModel()

        vm.onClientQueryChange("О")
        vm.onClientQueryChange("Оле")
        main.dispatcher.scheduler.advanceTimeBy(AppointmentFormViewModel.SEARCH_DEBOUNCE_MS + 1)
        main.dispatcher.scheduler.runCurrent()

        assertEquals("one query, of two letters or more", listOf("Оле"), clients.queries)
        assertEquals(listOf("c1"), vm.state.value.clientResults.map { it.id })
        vm.selectClient(vm.state.value.clientResults.single())
        assertEquals(ClientChoice.Existing("c1", "Олена", "+380671234567"), vm.state.value.client)
    }

    @Test
    fun newClientNeedsAValidPhoneIfAny() {
        val vm = viewModel()
        vm.fillNew()
        assertTrue(vm.state.value.canSubmit)

        vm.onNewClientPhoneChange("067 12")
        assertFalse(vm.state.value.canSubmit)
        vm.onNewClientPhoneChange("+38 (067) 123-45-67")
        assertEquals("671234567", vm.state.value.newClientPhone)
        assertTrue(vm.state.value.canSubmit)
    }

    @Test
    fun bookingIsCreatedAndOpensItsDetails() = runTest {
        val vm = viewModel()
        vm.fillNew()
        vm.onNewClientPhoneChange("0671234567")
        vm.onNoteChange("  Дизайн на двох нігтях ")

        vm.effects.test {
            vm.submit()
            assertEquals(FormEffect.Saved("new", isNew = true), awaitItem())
        }
        val (booking, key) = appointments.created.single()
        assertEquals(ClientChoice.New("Лена", "+380671234567"), booking.client)
        assertEquals("manicure", booking.serviceId)
        assertEquals(OffsetDateTime.parse("2026-12-07T11:00+02:00"), booking.start)
        assertEquals("Дизайн на двох нігтях", booking.staffNote)
        assertEquals(true, booking.notifyClient)
        assertFalse(booking.outsideHours)
        assertEquals("key-1", key)
    }

    @Test
    fun theSameRequestAfterANetworkFailureReusesItsKeyAndAnotherGetsANewOne() = runTest {
        val vm = viewModel()
        vm.fillNew()
        appointments.nextFailure = ApiError.Network(IOException("lost"))

        vm.effects.test {
            vm.submit()
            assertEquals(FormEffect.ShowError(UserError.Network), awaitItem())
            appointments.nextFailure = ApiError.Network(IOException("lost"))
            vm.submit()
            assertEquals(FormEffect.ShowError(UserError.Network), awaitItem())
            vm.selectTime(LocalTime.of(14, 0))
            vm.submit()
            assertEquals(FormEffect.Saved("new", isNew = true), awaitItem())
        }
        assertEquals(listOf("key-1", "key-1", "key-2"), appointments.created.map { it.second })
    }

    @Test
    fun outsideTheWorkingHoursIsBookedOnlyAfterConfirmation() = runTest {
        val vm = viewModel()
        vm.fillNew(time = LocalTime.of(20, 0))
        appointments.nextFailure = ApiError.Http(422, Problem(422, ProblemCode.OUTSIDE_HOURS_CONFIRMATION_REQUIRED, null, null))

        vm.effects.test {
            vm.submit()
            assertTrue(vm.state.value.askOutsideHours)
            vm.confirmOutsideHours()
            assertEquals(FormEffect.Saved("new", isNew = true), awaitItem())
        }
        assertEquals(listOf(false, true), appointments.created.map { it.first.outsideHours })
        assertNotEquals("another request, another key", appointments.created[0].second, appointments.created[1].second)
    }

    @Test
    fun takenTimeShowsTheServerAlternatives() {
        val vm = viewModel()
        vm.fillNew()
        val alternatives = Json.parseToJsonElement(
            """[{"start":"2026-12-07T14:00:00+02:00","end":"2026-12-07T15:00:00+02:00","staff_id":"s1"},
               {"start":"2026-12-08T09:00:00+02:00","end":"2026-12-08T10:00:00+02:00","staff_id":"s1"}]""",
        )
        appointments.nextFailure = ApiError.Http(409, Problem(409, ProblemCode.SLOT_TAKEN, null, null, extensions = JsonObject(mapOf("alternatives" to alternatives))))
        val slotCalls = availability.calls.size

        vm.submit()

        assertEquals(listOf("14:00", "09:00"), vm.state.value.alternatives?.map { it.start.toLocalTime().toString() })
        assertEquals("the windows are re-read", slotCalls + 1, availability.calls.size)
        vm.selectAlternative(vm.state.value.alternatives!![1])
        assertEquals(today.plusDays(1), vm.state.value.date)
        assertEquals(LocalTime.of(9, 0), vm.state.value.time)
        assertNull(vm.state.value.alternatives)
    }

    @Test
    fun validationErrorsGoToTheirFields() = runTest {
        val vm = viewModel()
        vm.fillNew()
        appointments.nextFailure = ApiError.Http(
            422,
            Problem(422, ProblemCode.VALIDATION_FAILED, null, null, fieldErrors = mapOf("client.phone" to listOf("Невірний номер"), "start" to listOf("Занадто далеко"))),
        )

        vm.submit()

        assertEquals(mapOf(FormField.Phone to "Невірний номер", FormField.Time to "Занадто далеко"), vm.state.value.fieldErrors)
    }

    @Test
    fun rescheduleSendsOnlyWhatChanged() = runTest {
        val start = at(today.plusDays(1), 10)
        appointments.byId["a1"] = Appointment(
            id = "a1",
            status = AppointmentStatus.Confirmed,
            startsAt = start,
            endsAt = start.plusHours(1),
            clientName = "Олена",
            clientPhone = null,
            items = listOf(
                AppointmentItem("manicure", "Манікюр", ServiceKind.Main, 60, null),
                AppointmentItem("design", "Дизайн", ServiceKind.Addon, 15, null),
            ),
            totalPrice = null,
            clientComment = null,
            staffNote = null,
            staffId = "s1",
            version = 4,
        )
        val vm = viewModel(AppointmentFormKey(appointmentId = "a1"))
        assertEquals(today.plusDays(1), vm.state.value.date)
        assertEquals(LocalTime.of(10, 0), vm.state.value.time)
        assertEquals("manicure", vm.state.value.serviceId)
        assertEquals(listOf("design"), vm.state.value.addonIds)
        // The windows leave the appointment itself out, so its own time is offered as free (acceptance of 1.4).
        assertTrue(availability.calls.isNotEmpty())
        assertTrue(availability.calls.all { it.excludeAppointmentId == "a1" })

        vm.effects.test {
            vm.selectTime(LocalTime.of(14, 0))
            vm.submit()
            assertEquals(FormEffect.Saved("a1", isNew = false), awaitItem())
            vm.selectService("pedicure")
            vm.submit()
            assertEquals(FormEffect.Saved("a1", isNew = false), awaitItem())
        }
        val (_, sameServices, version) = appointments.reschedules[0]
        assertEquals(OffsetDateTime.parse("2026-12-08T14:00+02:00"), sameServices.start)
        assertNull(sameServices.serviceId)
        assertNull(sameServices.staffId)
        assertEquals(4L, version)
        val otherService = appointments.reschedules[1].second
        assertEquals("pedicure", otherService.serviceId)
        assertEquals(emptyList<String>(), otherService.addonIds)
    }

    @Test
    fun studioOwnerChoosesTheMasterOfTheBookingAndItsWindows() = runTest {
        val staff = listOf(StaffMember("s1", "Олена"), StaffMember("s2", "Ірина"))
        sessions.state.value = Session("Олена", "Студія", KYIV, tenantUi = TenantUi(TenantMode.Studio, MembershipRole.Owner, "s1", staff))
        val vm = viewModel(AppointmentFormKey(staffId = "s2"))
        assertEquals("the master of the tapped day", "s2", vm.state.value.staffId)

        vm.fillNew()
        assertEquals("s2", availability.calls.last().staff)
        vm.selectStaff("s1")
        assertEquals("s1", availability.calls.last().staff)
        vm.submit()

        assertEquals("s1", appointments.created.single().first.staffId)
    }

    @Test
    fun failedLoadCanBeRetried() {
        services.loadFailure = ApiError.Network(IOException("offline"))
        val vm = viewModel()
        assertEquals(UserError.Network, vm.state.value.loadError)

        services.loadFailure = null
        vm.load()

        assertNull(vm.state.value.loadError)
        assertEquals(2, services.listCalls)
    }
}
