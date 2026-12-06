package ua.nails.core.database

import androidx.room3.Room
import androidx.test.core.app.ApplicationProvider
import app.cash.turbine.test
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

/** Room 3 DAO on an in-memory database, Robolectric SDK 36 (robolectric.properties). */
@RunWith(RobolectricTestRunner::class)
@Config(application = android.app.Application::class)
class CalendarCacheDaoTest {
    private lateinit var db: NailsCacheDatabase
    private lateinit var dao: CalendarCacheDao

    @Before
    fun setUp() {
        db = Room.inMemoryDatabaseBuilder(ApplicationProvider.getApplicationContext(), NailsCacheDatabase::class.java).build()
        dao = db.calendarCacheDao()
    }

    @After
    fun tearDown() = db.close()

    private fun day(
        date: String,
        appointments: List<Pair<String, String>> = emptyList(),
        staff: List<String> = listOf("s1"),
        fetchedAt: Long = 1_000,
    ) = CalendarDayRows(
        day = CalendarDayEntity(date, fetchedAt, calendarVersion = 1),
        staff = staff.mapIndexed { index, id -> StaffDayEntity(date, id, index) },
        intervals = staff.flatMap { id ->
            listOf(
                IntervalEntity(date = date, staffId = id, kind = IntervalKind.Work, startsAt = "${date}T09:00:00+02:00", endsAt = "${date}T13:00:00+02:00"),
                IntervalEntity(date = date, staffId = id, kind = IntervalKind.Break, startsAt = "${date}T13:00:00+02:00", endsAt = "${date}T14:00:00+02:00"),
            )
        },
        appointments = appointments.map { (id, staffId) ->
            CalendarAppointmentEntity(
                id = id,
                date = date,
                staffId = staffId,
                status = "confirmed",
                startsAt = "${date}T10:00:00+02:00",
                endsAt = "${date}T11:00:00+02:00",
                bufferBeforeMin = 0,
                bufferAfterMin = 15,
                clientName = "Ірина",
                serviceNames = listOf("Манікюр", "Дизайн"),
            )
        },
    )

    private suspend fun replace(from: String, to: String, vararg days: CalendarDayRows) =
        dao.replaceRange(from, to, days.toList(), keepFrom = "2026-11-01", keepTo = "2027-02-28")

    @Test
    fun storesDaysWithMastersIntervalsAndAppointments() = runTest {
        replace("2026-12-07", "2026-12-08", day("2026-12-07", listOf("a1" to "s1", "a2" to "s2"), staff = listOf("s1", "s2")), day("2026-12-08"))

        val days = dao.observeDays("2026-12-01", "2026-12-31").first()

        assertEquals(listOf("2026-12-07", "2026-12-08"), days.map { it.day.date })
        val monday = days[0]
        assertEquals(listOf("s1", "s2"), monday.staff.sortedBy { it.staffDay.position }.map { it.staffDay.staffId })
        val s1 = monday.staff.single { it.staffDay.staffId == "s1" }
        assertEquals(setOf(IntervalKind.Work, IntervalKind.Break), s1.intervals.map { it.kind }.toSet())
        assertEquals(listOf("Манікюр", "Дизайн"), s1.appointments.single().serviceNames)
        assertEquals("a day without appointments is still cached", emptyList<Any>(), days[1].staff.single().appointments)
    }

    @Test
    fun refreshShowsChangesAndDeletions() = runTest {
        replace("2026-12-07", "2026-12-08", day("2026-12-07", listOf("a1" to "s1", "a2" to "s1")), day("2026-12-08", listOf("a3" to "s1")))

        dao.observeDays("2026-12-07", "2026-12-08").test {
            assertEquals(3, awaitItem().sumOf { day -> day.staff.sumOf { it.appointments.size } })

            // The server no longer returns a2 (cancelled) and the 8th is now empty.
            replace("2026-12-07", "2026-12-08", day("2026-12-07", listOf("a1" to "s1"), fetchedAt = 2_000), day("2026-12-08", fetchedAt = 2_000))

            // Room notifies after the commit, asynchronously.
            var refreshed = awaitItem()
            while (refreshed.any { it.day.fetchedAt != 2_000L }) refreshed = awaitItem()
            assertEquals(listOf("a1"), refreshed.flatMap { day -> day.staff.flatMap { it.appointments } }.map { it.id })
            assertTrue(refreshed.all { it.day.fetchedAt == 2_000L })
            cancelAndIgnoreRemainingEvents()
        }
    }

    @Test
    fun refreshOfOneDayKeepsTheOthers() = runTest {
        replace("2026-12-07", "2026-12-09", day("2026-12-07", listOf("a1" to "s1")), day("2026-12-08"), day("2026-12-09"))

        replace("2026-12-08", "2026-12-08", day("2026-12-08", listOf("a2" to "s1")))

        val days = dao.observeDays("2026-12-07", "2026-12-09").first()
        assertEquals(listOf("2026-12-07", "2026-12-08", "2026-12-09"), days.map { it.day.date })
        assertEquals(listOf("a2"), days[1].staff.single().appointments.map { it.id })
    }

    @Test
    fun dayMissingFromTheAnswerIsDropped() = runTest {
        replace("2026-12-07", "2026-12-08", day("2026-12-07"), day("2026-12-08"))

        replace("2026-12-07", "2026-12-08", day("2026-12-07"))

        assertEquals(listOf("2026-12-07"), dao.observeDays("2026-12-01", "2026-12-31").first().map { it.day.date })
    }

    @Test
    fun movedAppointmentLeavesTheOldDay() = runTest {
        replace("2026-12-07", "2026-12-08", day("2026-12-07", listOf("a1" to "s1")), day("2026-12-08"))

        // Only the 8th is refreshed, and a1 is there now.
        replace("2026-12-08", "2026-12-08", day("2026-12-08", listOf("a1" to "s1")))

        val days = dao.observeDays("2026-12-07", "2026-12-08").first()
        assertEquals(emptyList<Any>(), days[0].staff.single().appointments)
        assertEquals(listOf("a1"), days[1].staff.single().appointments.map { it.id })
    }

    @Test
    fun daysOutsideTheKeptWindowAndEverythingOnClearGo() = runTest {
        dao.replaceRange("2026-10-01", "2026-10-01", listOf(day("2026-10-01")), keepFrom = "2026-09-01", keepTo = "2026-12-31")
        dao.replaceRange("2026-12-07", "2026-12-07", listOf(day("2026-12-07", listOf("a1" to "s1"))), keepFrom = "2026-11-01", keepTo = "2027-02-28")
        assertEquals(listOf("2026-12-07"), dao.observeDays("2026-01-01", "2027-12-31").first().map { it.day.date })

        dao.clear()

        assertEquals(emptyList<Any>(), dao.observeDays("2026-01-01", "2027-12-31").first())
    }
}
