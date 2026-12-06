package ua.nails.core.data.calendar

import androidx.room3.Room
import androidx.test.core.app.ApplicationProvider
import java.io.IOException
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.ZoneOffset
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import ua.nails.core.database.NailsCacheDatabase
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Calendar
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.Me
import ua.nails.core.model.StaffDay
import ua.nails.core.model.TimeSpan
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.IssuedToken
import ua.nails.core.network.MasterNetworkDataSource

/**
 * Criteria of plan task 1.4.1 on the data layer: offline the last loaded "Сьогодні" and "Тиждень" are there, and a
 * refresh after the network is back shows changes and deletions. Real Room 3 (in memory, Robolectric SDK 36).
 */
@RunWith(RobolectricTestRunner::class)
@Config(application = android.app.Application::class)
class OfflineFirstCalendarRepositoryTest {
    private val kyiv = ZoneId.of("Europe/Kyiv")
    private val monday = LocalDate.of(2026, 12, 7)
    private val sunday = monday.plusDays(6)
    private val network = FakeCalendarNetwork()
    private var now = Instant.parse("2026-12-07T08:00:00Z")
    private val clock = object : Clock() {
        override fun getZone(): ZoneId = ZoneOffset.UTC
        override fun withZone(zone: ZoneId): Clock = fixed(now, zone)
        override fun instant(): Instant = now
    }
    private lateinit var db: NailsCacheDatabase
    private lateinit var repository: OfflineFirstCalendarRepository

    @Before
    fun setUp() {
        db = Room.inMemoryDatabaseBuilder(ApplicationProvider.getApplicationContext(), NailsCacheDatabase::class.java).build()
        repository = OfflineFirstCalendarRepository(network, db.calendarCacheDao(), clock)
    }

    @After
    fun tearDown() = db.close()

    @Test
    fun weekLoadedOnlineIsReadOfflineWithItsTime() = runTest {
        network.days = (0L..6L).associate { offset ->
            val date = monday.plusDays(offset)
            date to day(date, appointment("a$offset", date, hour = 10))
        }

        assertEquals(ApiResult.Success(Unit), repository.refresh(monday, sunday))
        network.failure = ApiError.Network(IOException("offline"))
        now = now.plusSeconds(3_600)
        assertTrue(repository.refresh(monday, sunday) is ApiResult.Failure)

        val cached = repository.observeCached(monday, sunday).first()
        assertEquals((0L..6L).map { monday.plusDays(it) }, cached.keys.sorted())
        assertEquals(listOf("a2"), cached.getValue(monday.plusDays(2)).value.appointments.map { it.id })
        assertEquals("time of the last successful load", Instant.parse("2026-12-07T08:00:00Z"), cached.getValue(monday).fetchedAt)
        val block = cached.getValue(monday).value.appointments.single()
        assertEquals(OffsetDateTime.parse("2026-12-07T10:00:00+02:00"), block.startsAt)
        assertEquals(listOf("Манікюр"), block.serviceNames)
        assertEquals(AppointmentStatus.Confirmed, block.status)
        assertEquals(1, cached.getValue(monday).value.staff.single().breaks.size)
    }

    @Test
    fun refreshAfterReconnectShowsChangesAndDeletions() = runTest {
        network.days = mapOf(
            monday to day(monday, appointment("a1", monday, hour = 10), appointment("a2", monday, hour = 12)),
            monday.plusDays(1) to day(monday.plusDays(1), appointment("a3", monday.plusDays(1), hour = 9)),
        )
        repository.refresh(monday, monday.plusDays(1))

        // Meanwhile a2 was cancelled, a1 moved to 11:00, a3 moved to Monday and Tuesday became a day off.
        network.days = mapOf(
            monday to day(monday, appointment("a1", monday, hour = 11), appointment("a3", monday, hour = 15)),
            monday.plusDays(1) to CalendarDay(monday.plusDays(1), listOf(StaffDay("s1", emptyList(), emptyList(), emptyList()))),
        )
        now = now.plusSeconds(60)
        repository.refresh(monday, monday.plusDays(1))

        val cached = repository.observeCached(monday, monday.plusDays(1)).first()
        val mondayBlocks = cached.getValue(monday).value.appointments
        assertEquals(listOf("a1", "a3"), mondayBlocks.map { it.id })
        assertEquals(11, mondayBlocks[0].startsAt.hour)
        assertEquals(emptyList<CalendarAppointment>(), cached.getValue(monday.plusDays(1)).value.appointments)
        assertEquals(emptyList<TimeSpan>(), cached.getValue(monday.plusDays(1)).value.staff.single().workIntervals)
        assertEquals(now, cached.getValue(monday).fetchedAt)
    }

    @Test
    fun failedRefreshKeepsTheCache() = runTest {
        network.days = mapOf(monday to day(monday, appointment("a1", monday, hour = 10)))
        repository.refresh(monday, monday)

        network.failure = ApiError.Http(500, null)
        val result = repository.refresh(monday, monday)

        assertTrue((result as ApiResult.Failure).error is ApiError.Http)
        assertEquals(listOf("a1"), repository.observeCached(monday, monday).first().getValue(monday).value.appointments.map { it.id })
    }

    @Test
    fun onlyTheLatestDaysAroundTodayAreKept() = runTest {
        val farPast = monday.minusDays(60)
        val farFuture = monday.plusDays(200)
        network.days = listOf(farPast, monday, farFuture).associateWith { day(it) }

        repository.refresh(farPast, farPast)
        repository.refresh(farFuture, farFuture)
        assertEquals("the far date the master opened is shown", setOf(farFuture), repository.observeCached(farFuture, farFuture).first().keys)
        repository.refresh(monday, monday)

        val all = repository.observeCached(monday.minusYears(1), monday.plusYears(1)).first()
        assertEquals(setOf(monday), all.keys)
    }

    private fun day(date: LocalDate, vararg appointments: CalendarAppointment) = CalendarDay(
        date = date,
        staff = listOf(
            StaffDay(
                staffId = "s1",
                workIntervals = listOf(span(date, 9, 13), span(date, 14, 18)),
                breaks = listOf(span(date, 13, 14)),
                appointments = appointments.toList(),
            ),
        ),
    )

    private fun span(date: LocalDate, from: Int, to: Int) =
        TimeSpan(date.atTime(from, 0).atZone(kyiv).toOffsetDateTime(), date.atTime(to, 0).atZone(kyiv).toOffsetDateTime())

    private fun appointment(id: String, date: LocalDate, hour: Int) = CalendarAppointment(
        id = id,
        staffId = "s1",
        status = AppointmentStatus.Confirmed,
        startsAt = date.atTime(hour, 0).atZone(kyiv).toOffsetDateTime(),
        endsAt = date.atTime(hour + 1, 0).atZone(kyiv).toOffsetDateTime(),
        bufferBeforeMin = 0,
        bufferAfterMin = 15,
        clientName = "Ірина",
        serviceNames = listOf("Манікюр"),
    )

    private inner class FakeCalendarNetwork : MasterNetworkDataSource {
        var days: Map<LocalDate, CalendarDay> = emptyMap()
        var failure: ApiError? = null

        override suspend fun calendar(from: LocalDate, to: LocalDate): ApiResult<Calendar> {
            failure?.let { return ApiResult.Failure(it) }
            val inRange = generateSequence(from) { it.plusDays(1) }.takeWhile { !it.isAfter(to) }.mapNotNull { days[it] }.toList()
            return ApiResult.Success(Calendar(from, to, kyiv, calendarVersion = 1, days = inRange))
        }

        override suspend fun issueToken(phone: String, code: String, deviceId: String, deviceName: String): ApiResult<IssuedToken> =
            error("not used")

        override suspend fun logout(): ApiResult<Unit> = error("not used")

        override suspend fun me(): ApiResult<Me> = error("not used")

        override suspend fun appointments(from: LocalDate, to: LocalDate): ApiResult<List<Appointment>> = error("not used")
    }
}
