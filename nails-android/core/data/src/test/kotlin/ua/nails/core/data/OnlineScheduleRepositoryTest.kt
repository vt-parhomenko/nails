package ua.nails.core.data

import java.io.IOException
import java.time.Clock
import java.time.DayOfWeek
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneOffset
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.test.UnconfinedTestDispatcher
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.data.calendar.CalendarRepository
import ua.nails.core.model.Cached
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.DayMinute
import ua.nails.core.model.ExceptionMode
import ua.nails.core.model.ScheduleException
import ua.nails.core.model.ScheduleExceptionDraft
import ua.nails.core.model.ScheduleInterval
import ua.nails.core.model.Session
import ua.nails.core.model.WeeklyTemplate
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

/** A schedule change re-reads the cached days it touched, so «Сьогодні» and «Тиждень» show the new working time. */
@OptIn(ExperimentalCoroutinesApi::class)
class OnlineScheduleRepositoryTest {
    private val refreshed = mutableListOf<ClosedRange<LocalDate>>()

    private val calendar = object : CalendarRepository {
        override fun observeCached(from: LocalDate, to: LocalDate): Flow<Map<LocalDate, Cached<CalendarDay>>> = emptyFlow()

        override fun observeCachedAppointment(id: String): Flow<CalendarAppointment?> = emptyFlow()

        override suspend fun refresh(from: LocalDate, to: LocalDate): ApiResult<Unit> {
            refreshed += from..to
            return ApiResult.Success(Unit)
        }
    }

    private val sessions = object : SessionRepository {
        override val session: Flow<Session?> = flowOf(Session("Олена", "Студія", Session.DEFAULT_TIME_ZONE))

        override suspend fun login(phone: String, code: String): ApiResult<Session> = error("not used")

        override suspend fun refreshProfile(): ApiResult<Unit> = error("not used")

        override suspend fun logout() = Unit
    }

    /** 2026-12-07 in Kyiv. */
    private val clock = Clock.fixed(Instant.parse("2026-12-07T10:00:00Z"), ZoneOffset.UTC)
    private val today = LocalDate.of(2026, 12, 7)
    private var failure: ApiError? = null

    private val network = object : UnusedNetwork() {
        override suspend fun setScheduleTemplate(staffId: String, validFrom: LocalDate?, intervals: List<ScheduleInterval>) =
            failure?.let { ApiResult.Failure(it) } ?: ApiResult.Success(listOf(WeeklyTemplate("t1", validFrom ?: today, null, intervals)))

        override suspend fun createScheduleException(staffId: String, exception: ScheduleExceptionDraft) =
            failure?.let { ApiResult.Failure(it) } ?: ApiResult.Success(exception.toException(1))

        override suspend fun updateScheduleException(staffId: String, id: String, version: Long, exception: ScheduleExceptionDraft) =
            ApiResult.Success(exception.toException(version + 1))

        override suspend fun deleteScheduleException(staffId: String, id: String): ApiResult<Unit> = ApiResult.Success(Unit)
    }

    private fun ScheduleExceptionDraft.toException(version: Long) =
        ScheduleException("e1", "s1", dateFrom, dateTo, mode, note, intervals, version = version)

    @Test
    fun aNewTemplateReReadsTheCachedWindowInCalendarSizedRequests() = runTest {
        val repository = OnlineScheduleRepository(network, calendar, sessions, clock, CoroutineScope(UnconfinedTestDispatcher(testScheduler)))
        val monday = listOf(ScheduleInterval(DayOfWeek.MONDAY, DayMinute.of(9), DayMinute.of(18)))

        repository.setTemplate("s1", null, monday)
        repository.setTemplate("s1", today.plusDays(50), monday)

        assertEquals(
            "today … +62 days in requests of at most 42 days; a later start re-reads from there",
            listOf(today..today.plusDays(41), today.plusDays(42)..today.plusDays(62), today.plusDays(50)..today.plusDays(62)),
            refreshed,
        )
    }

    @Test
    fun exceptionsReReadTheirOldAndNewDatesOnlyInsideTheCache() = runTest {
        val repository = OnlineScheduleRepository(network, calendar, sessions, clock, CoroutineScope(UnconfinedTestDispatcher(testScheduler)))
        val draft = ScheduleExceptionDraft(today.plusDays(3), today.plusDays(4), ExceptionMode.DayOff, null, emptyList())

        val created = (repository.createException("s1", draft) as ApiResult.Success).value
        repository.updateException("s1", created, draft.copy(dateFrom = today.plusDays(10), dateTo = today.plusDays(10)))
        repository.deleteException("s1", created.copy(dateFrom = today.plusDays(100), dateTo = today.plusDays(101)))

        assertEquals(
            "far dates are not cached, nothing to re-read",
            listOf(today.plusDays(3)..today.plusDays(4), today.plusDays(3)..today.plusDays(10)),
            refreshed,
        )
    }

    @Test
    fun aRefusedChangeReReadsNothing() = runTest {
        val repository = OnlineScheduleRepository(network, calendar, sessions, clock, CoroutineScope(UnconfinedTestDispatcher(testScheduler)))
        failure = ApiError.Network(IOException("offline"))

        repository.setTemplate("s1", null, emptyList())
        repository.createException("s1", ScheduleExceptionDraft(today, today, ExceptionMode.DayOff, null, emptyList()))

        assertTrue(refreshed.isEmpty())
    }
}
