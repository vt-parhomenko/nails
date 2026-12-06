package ua.nails.feature.schedule

import java.io.IOException
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.ZoneOffset
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.data.AppointmentsRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Session
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

class TodayViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val kyiv = ZoneId.of("Europe/Kyiv")

    // 2026-12-06 23:30 in Kyiv is still the 6th there but already 21:30 UTC: "today" must follow the tenant zone.
    private val clock = Clock.fixed(Instant.parse("2026-12-06T21:30:00Z"), ZoneOffset.UTC)
    private val today = LocalDate.of(2026, 12, 6)
    private val sessions = FakeSessions(Session("Олена", "Студія", kyiv))
    private val appointments = FakeAppointments()

    private fun viewModel() = TodayViewModel(sessions, appointments, clock)

    @Test
    fun anchorAndTodayFollowTenantTimeZone() {
        val vm = viewModel()
        assertEquals(today, vm.state.value.anchor)
        assertEquals(today, vm.state.value.today)
        assertEquals(kyiv, vm.state.value.zone)

        sessions.state.value = Session("Олена", "Студія", ZoneId.of("Asia/Tokyo"))
        assertEquals("anchor stays fixed", today, vm.state.value.anchor)
        assertEquals(LocalDate.of(2026, 12, 7), vm.state.value.today)
    }

    @Test
    fun shownDayIsLoadedOnce() {
        appointments.results[today] = ApiResult.Success(listOf(appointment("a1")))
        val vm = viewModel()

        vm.onDayShown(today)
        vm.onDayShown(today)

        assertEquals(listOf(today), appointments.calls)
        assertEquals(DayContent.Loaded(listOf(appointment("a1"))), vm.state.value.day(today).content)
    }

    @Test
    fun refreshKeepsListWhileLoadingAndReplacesIt() {
        appointments.results[today] = ApiResult.Success(listOf(appointment("a1")))
        val vm = viewModel()
        vm.onDayShown(today)

        val pending = CompletableDeferred<ApiResult<List<Appointment>>>()
        appointments.pending = pending
        vm.refresh(today)
        val refreshing = vm.state.value.day(today)
        assertTrue(refreshing.isRefreshing)
        assertEquals(DayContent.Loaded(listOf(appointment("a1"))), refreshing.content)
        vm.refresh(today) // ignored while refreshing

        pending.complete(ApiResult.Success(listOf(appointment("a1"), appointment("a2"))))
        val done = vm.state.value.day(today)
        assertEquals(false, done.isRefreshing)
        assertEquals(2, (done.content as DayContent.Loaded).appointments.size)
        assertEquals(2, appointments.calls.size)
    }

    @Test
    fun failedDayShowsErrorAndIsRetriedWhenShownAgain() {
        appointments.results[today] = ApiResult.Failure(ApiError.Network(IOException("offline")))
        val vm = viewModel()

        vm.onDayShown(today)
        assertEquals(DayContent.Failed(DayError.Network), vm.state.value.day(today).content)

        appointments.results[today] = ApiResult.Success(emptyList())
        vm.onDayShown(today)
        assertEquals(DayContent.Loaded(emptyList()), vm.state.value.day(today).content)
    }

    @Test
    fun errorsAreClassified() {
        val vm = viewModel()
        val tomorrow = today.plusDays(1)
        appointments.results[today] = ApiResult.Failure(ApiError.UpdateRequired(null))
        appointments.results[tomorrow] = ApiResult.Failure(ApiError.Http(500, null))

        vm.onDayShown(today)
        vm.onDayShown(tomorrow)

        assertEquals(DayContent.Failed(DayError.UpdateRequired), vm.state.value.day(today).content)
        assertEquals(DayContent.Failed(DayError.Server), vm.state.value.day(tomorrow).content)
    }

    @Test
    fun logoutDelegatesToRepository() {
        viewModel().logout()
        assertEquals(1, sessions.logouts)
    }

    private fun appointment(id: String) = Appointment(
        id = id,
        status = AppointmentStatus.Confirmed,
        startsAt = OffsetDateTime.parse("2026-12-06T10:00:00+02:00"),
        endsAt = OffsetDateTime.parse("2026-12-06T11:00:00+02:00"),
        clientName = "Олена",
        clientPhone = null,
        services = listOf("Манікюр"),
        totalPrice = null,
        clientComment = null,
        staffNote = null,
    )

    private class FakeSessions(initial: Session) : SessionRepository {
        val state = MutableStateFlow<Session?>(initial)
        var logouts = 0
        override val session = state
        override suspend fun login(phone: String, code: String): ApiResult<Session> = error("not used")
        override suspend fun logout() {
            logouts++
        }
    }

    private class FakeAppointments : AppointmentsRepository {
        val results = mutableMapOf<LocalDate, ApiResult<List<Appointment>>>()
        var pending: CompletableDeferred<ApiResult<List<Appointment>>>? = null
        val calls = mutableListOf<LocalDate>()

        override suspend fun appointmentsForDay(date: LocalDate): ApiResult<List<Appointment>> {
            calls += date
            pending?.let {
                pending = null
                return it.await()
            }
            return results.getValue(date)
        }
    }
}
