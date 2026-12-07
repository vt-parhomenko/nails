package ua.nails.core.data

import java.io.IOException
import java.time.LocalDate
import java.time.OffsetDateTime
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import kotlinx.coroutines.test.UnconfinedTestDispatcher
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Test
import ua.nails.core.data.calendar.CalendarRepository
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Cached
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.Reschedule
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

@OptIn(ExperimentalCoroutinesApi::class)
class OnlineAppointmentsRepositoryTest {
    private val refreshed = mutableListOf<ClosedRange<LocalDate>>()

    private val calendar = object : CalendarRepository {
        override fun observeCached(from: LocalDate, to: LocalDate): Flow<Map<LocalDate, Cached<CalendarDay>>> = emptyFlow()

        override fun observeCachedAppointment(id: String): Flow<CalendarAppointment?> = emptyFlow()

        override suspend fun refresh(from: LocalDate, to: LocalDate): ApiResult<Unit> {
            refreshed += from..to
            return ApiResult.Success(Unit)
        }
    }

    private var answer: ApiResult<Appointment> = ApiResult.Success(appointment("2026-12-09T12:00:00+02:00"))

    private val network = object : UnusedNetwork() {
        override suspend fun appointmentAction(id: String, action: AppointmentAction, version: Long?) = answer

        override suspend fun reschedule(id: String, reschedule: Reschedule, version: Long?) = answer

        override suspend fun updateStaffNote(id: String, version: Long, note: String?) = answer
    }

    private fun appointment(start: String) = Appointment(
        id = "a1",
        status = AppointmentStatus.Confirmed,
        startsAt = OffsetDateTime.parse(start),
        endsAt = OffsetDateTime.parse(start).plusHours(1),
        clientName = null,
        clientPhone = null,
        items = emptyList(),
        totalPrice = null,
        clientComment = null,
        staffNote = null,
    )

    @Test
    fun changesReReadTheCachedDaysTheyTouched() = runTest {
        val repository = OnlineAppointmentsRepository(network, calendar, CoroutineScope(UnconfinedTestDispatcher(testScheduler)))
        val day = LocalDate.of(2026, 12, 9)

        repository.act("a1", AppointmentAction.NoShow, version = 2)
        repository.reschedule(
            "a1",
            Reschedule(OffsetDateTime.parse("2026-12-09T12:00:00+02:00"), null, null, emptyList(), outsideHours = false, notifyClient = true),
            version = 3,
            previousDate = LocalDate.of(2026, 12, 8),
        )
        repository.updateStaffNote("a1", version = 4, note = "Нотатка")

        assertEquals(
            "the note is not in the calendar",
            listOf(day..day, day..day, LocalDate.of(2026, 12, 8)..LocalDate.of(2026, 12, 8)),
            refreshed,
        )
    }

    @Test
    fun failedChangeTouchesNothing() = runTest {
        answer = ApiResult.Failure(ApiError.Network(IOException("offline")))
        val repository = OnlineAppointmentsRepository(network, calendar, CoroutineScope(UnconfinedTestDispatcher(testScheduler)))

        repository.act("a1", AppointmentAction.NoShow, version = 2)

        assertEquals(emptyList<ClosedRange<LocalDate>>(), refreshed)
    }
}
