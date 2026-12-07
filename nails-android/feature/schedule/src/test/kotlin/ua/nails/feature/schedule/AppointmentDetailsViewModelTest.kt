package ua.nails.feature.schedule

import app.cash.turbine.test
import java.io.IOException
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneOffset
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Rule
import org.junit.Test
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.CancelReason
import ua.nails.core.model.Session
import ua.nails.core.network.ApiError
import ua.nails.core.network.Problem
import ua.nails.core.network.ProblemCode
import ua.nails.core.testing.FakeAppointmentsRepository
import ua.nails.core.testing.FakeCalendarRepository
import ua.nails.core.testing.FakeRefreshCoordinator
import ua.nails.core.testing.FakeSessionRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestCalendar
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.ui.error.UserError

class AppointmentDetailsViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    // 2026-12-07 12:00 in Kyiv.
    private val clock = Clock.fixed(Instant.parse("2026-12-07T10:00:00Z"), ZoneOffset.UTC)
    private val today = LocalDate.of(2026, 12, 7)
    private val sessions = FakeSessionRepository(Session("Олена", "Студія", KYIV))
    private val calendar = FakeCalendarRepository()
    private val appointments = FakeAppointmentsRepository()
    private val refreshes = FakeRefreshCoordinator()

    private fun at(hour: Int) = today.atTime(hour, 0).atZone(KYIV).toOffsetDateTime()

    private fun appointment(status: AppointmentStatus = AppointmentStatus.Confirmed, start: OffsetDateTime = at(15), version: Long = 3) = Appointment(
        id = "a1",
        status = status,
        startsAt = start,
        endsAt = start.plusHours(1),
        clientName = "Олена",
        clientPhone = "+380671234567",
        items = emptyList(),
        totalPrice = null,
        clientComment = null,
        staffNote = null,
        version = version,
    )

    private fun viewModel() = AppointmentDetailsViewModel("a1", sessions, calendar, appointments, refreshes, clock)

    @Test
    fun actionsFollowTheStatusAndTheStart() {
        val now = at(12).toInstant()
        assertEquals(
            listOf(DetailsAction.Confirm, DetailsAction.Decline, DetailsAction.Reschedule, DetailsAction.Cancel),
            availableActions(AppointmentStatus.Pending, at(15), now),
        )
        assertEquals(listOf(DetailsAction.Reschedule, DetailsAction.Cancel), availableActions(AppointmentStatus.Confirmed, at(15), now))
        assertEquals(
            "after the start: done or no-show",
            listOf(DetailsAction.Complete, DetailsAction.NoShow, DetailsAction.Reschedule, DetailsAction.Cancel),
            availableActions(AppointmentStatus.Confirmed, at(11), now),
        )
        assertEquals(listOf(DetailsAction.EditFinalPrice), availableActions(AppointmentStatus.Completed, at(11), now))
        listOf(AppointmentStatus.Cancelled, AppointmentStatus.Declined, AppointmentStatus.NoShow, AppointmentStatus.Unknown).forEach {
            assertEquals(emptyList<DetailsAction>(), availableActions(it, at(11), now))
        }
    }

    @Test
    fun visibleScreenLoadsTheAppointment() {
        appointments.byId["a1"] = appointment()
        val vm = viewModel()

        vm.onVisible()

        assertEquals("a1", vm.state.value.appointment?.id)
        assertEquals(false, vm.state.value.isLoading)
        assertEquals(listOf(DetailsAction.Reschedule, DetailsAction.Cancel), vm.state.value.actions)
    }

    @Test
    fun offlineTheCachedBlockIsShownWithItsActionsKnownButNotLoaded() {
        calendar.seed(TestCalendar.day(today, TestCalendar.appointment("a1", today, 15, status = AppointmentStatus.Pending)))
        appointments.detailFailure = ApiError.Network(IOException("offline"))
        val vm = viewModel()

        vm.onVisible()

        assertNull(vm.state.value.appointment)
        assertEquals("a1", vm.state.value.cached?.id)
        assertEquals(UserError.Network, vm.state.value.loadError)
        assertEquals(DetailsAction.Confirm, vm.state.value.actions.first())
    }

    @Test
    fun actionSendsTheShownVersionAndShowsTheResult() = runTest {
        appointments.byId["a1"] = appointment(AppointmentStatus.Pending, version = 7)
        val vm = viewModel()
        vm.onVisible()

        vm.effects.test {
            vm.perform(AppointmentAction.Cancel(CancelReason.ClientCancelled, notifyClient = true))

            assertEquals(DetailsEffect.ShowMessage(R.string.details_cancelled), awaitItem())
        }
        assertEquals(Triple("a1", AppointmentAction.Cancel(CancelReason.ClientCancelled, true) as AppointmentAction, 7L), appointments.actions.single())
        assertEquals(AppointmentStatus.Cancelled, vm.state.value.appointment?.status)
        assertEquals(emptyList<DetailsAction>(), vm.state.value.actions)
    }

    @Test
    fun staleDataIsReloadedInsteadOfActedOn() = runTest {
        appointments.byId["a1"] = appointment(AppointmentStatus.Pending, version = 1)
        val vm = viewModel()
        vm.onVisible()
        // Meanwhile the client cancelled on the booking page.
        appointments.byId["a1"] = appointment(AppointmentStatus.Cancelled, version = 2)
        appointments.nextFailure = ApiError.Http(412, Problem(412, ProblemCode.VERSION_MISMATCH, null, null))

        vm.effects.test {
            vm.perform(AppointmentAction.Confirm(notifyClient = true))

            assertEquals(DetailsEffect.ShowError(UserError.Stale), awaitItem())
        }
        assertEquals(AppointmentStatus.Cancelled, vm.state.value.appointment?.status)
    }

    @Test
    fun actionNotAllowedAnyMoreIsExplainedAndReloaded() = runTest {
        appointments.byId["a1"] = appointment(AppointmentStatus.Confirmed, start = at(11))
        val vm = viewModel()
        vm.onVisible()
        appointments.nextFailure = ApiError.Http(
            422,
            Problem(422, ProblemCode.INVALID_STATUS_TRANSITION, null, null, extensions = JsonObject(mapOf("appointment_status" to JsonPrimitive("completed")))),
        )
        appointments.byId["a1"] = appointment(AppointmentStatus.Completed, start = at(11))

        vm.effects.test {
            vm.perform(AppointmentAction.NoShow)

            assertEquals(DetailsEffect.ShowMessage(R.string.details_changed_meanwhile), awaitItem())
        }
        assertEquals(AppointmentStatus.Completed, vm.state.value.appointment?.status)
    }

    @Test
    fun noteAndPaidAmountArePatchedWithTheVersion() = runTest {
        appointments.byId["a1"] = appointment(AppointmentStatus.Completed, start = at(9))
        val vm = viewModel()
        vm.onVisible()

        vm.effects.test {
            vm.saveNote("Любить мигдальну форму")
            assertEquals(DetailsEffect.ShowMessage(R.string.details_note_saved), awaitItem())
            vm.saveFinalPrice(70_000)
            assertEquals(DetailsEffect.ShowMessage(R.string.details_final_price_saved), awaitItem())
        }
        assertEquals("Любить мигдальну форму", vm.state.value.appointment?.staffNote)
        assertEquals(70_000L, vm.state.value.appointment?.finalPrice?.amountMinor)
    }

    @Test
    fun networkFailureOfAnActionKeepsTheAppointment() = runTest {
        appointments.byId["a1"] = appointment(AppointmentStatus.Pending)
        val vm = viewModel()
        vm.onVisible()
        appointments.nextFailure = ApiError.Network(IOException("offline"))

        vm.effects.test {
            vm.perform(AppointmentAction.Confirm(notifyClient = true))
            assertEquals(DetailsEffect.ShowError(UserError.Network), awaitItem())
        }
        assertEquals(AppointmentStatus.Pending, vm.state.value.appointment?.status)
        assertNull(vm.state.value.busy)
    }

    @Test
    fun deletedAppointmentIsNotShownFromTheCache() {
        calendar.seed(TestCalendar.day(today, TestCalendar.appointment("a1", today, 15)))
        val vm = viewModel()

        vm.onVisible()

        assertEquals(UserError.NotFound, vm.state.value.loadError)
        assertEquals("no actions for what is gone", emptyList<DetailsAction>(), vm.state.value.actions)
    }
}
