package ua.nails.feature.schedule

import java.time.Instant
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.StaffDay
import ua.nails.core.model.TimeSpan
import ua.nails.core.testing.TestCalendar
import ua.nails.core.testing.TestCalendar.KYIV

class TimelineTest {
    private val date = LocalDate.of(2026, 12, 7)

    private fun at(hour: Int, minute: Int = 0) = date.atTime(hour, minute).atZone(KYIV).toOffsetDateTime()

    private fun instant(hour: Int, minute: Int = 0) = at(hour, minute).toInstant()

    private fun appointment(id: String, from: Pair<Int, Int>, to: Pair<Int, Int>, staffId: String = "s1", before: Int = 0, after: Int = 0) =
        TestCalendar.appointment(id, date, from.first, staffId = staffId).copy(
            startsAt = at(from.first, from.second),
            endsAt = at(to.first, to.second),
            bufferBeforeMin = before,
            bufferAfterMin = after,
        )

    private fun day(vararg appointments: CalendarAppointment, staff: List<String> = listOf("s1")) = CalendarDay(
        date,
        staff.map { id ->
            StaffDay(
                staffId = id,
                workIntervals = listOf(TimeSpan(at(9), at(13)), TimeSpan(at(14), at(18))),
                breaks = listOf(TimeSpan(at(13), at(14))),
                appointments = appointments.filter { it.staffId == id },
            )
        },
    )

    private fun DayTimeline.describe(): List<String> = items.map { item ->
        when (item) {
            is TimelineItem.Booked -> "${item.appointment.id}:${item.phase}"
            is TimelineItem.Break -> "break ${item.start.toLocalTime()}-${item.end.toLocalTime()}"
            is TimelineItem.Free -> "free ${item.start.toLocalTime()}-${item.end.toLocalTime()}"
            is TimelineItem.Now -> "now"
        }
    }

    @Test
    fun freeTimeIsWorkingTimeMinusAppointmentsWithBuffers() {
        val timeline = buildTimeline(
            day(appointment("a1", 10 to 0, 11 to 30, after = 15), appointment("a2", 15 to 0, 17 to 0, before = 10)),
            staffId = null,
            now = instant(6),
            isToday = true,
        )

        assertEquals(
            listOf(
                "now",
                "free 09:00-10:00",
                "a1:Upcoming",
                "free 11:45-13:00",
                "break 13:00-14:00",
                "free 14:00-14:50",
                "a2:Upcoming",
                "free 17:00-18:00",
            ),
            timeline.describe(),
        )
        assertEquals(2, timeline.workingHours?.size)
    }

    @Test
    fun todayFreeTimeStartsFromNowRoundedUpAndShortGapsAreHidden() {
        val timeline = buildTimeline(
            // 12:50–13:00 is only ten minutes: no service fits.
            day(appointment("a1", 10 to 0, 11 to 0), appointment("a2", 11 to 30, 12 to 50)),
            staffId = null,
            now = instant(11, 1).plusSeconds(20),
            isToday = true,
        )

        assertEquals(
            listOf("a1:Past", "now", "free 11:05-11:30", "a2:Upcoming", "break 13:00-14:00", "free 14:00-18:00"),
            timeline.describe(),
        )
    }

    @Test
    fun appointmentInProgressStaysAboveTheNowLine() {
        val timeline = buildTimeline(
            day(appointment("a1", 10 to 0, 11 to 0), appointment("a2", 12 to 0, 12 to 30)),
            staffId = null,
            now = instant(10, 30),
            isToday = true,
        )

        assertEquals(
            listOf("a1:Current", "now", "free 11:00-12:00", "a2:Upcoming", "free 12:30-13:00", "break 13:00-14:00", "free 14:00-18:00"),
            timeline.describe(),
        )
    }

    @Test
    fun pastDayHasNoFreeTimeAndNoNowLine() {
        val timeline = buildTimeline(day(appointment("a1", 10 to 0, 11 to 0)), staffId = null, now = instant(20), isToday = false)

        assertEquals(listOf("a1:Past", "break 13:00-14:00"), timeline.describe())
    }

    @Test
    fun allMastersOfAStudioShowOnlyAppointments() {
        val all = day(appointment("a1", 10 to 0, 11 to 0, staffId = "s1"), appointment("a2", 9 to 0, 10 to 0, staffId = "s2"), staff = listOf("s1", "s2"))

        val everyone = buildTimeline(all, staffId = null, now = instant(6), isToday = false)
        val second = buildTimeline(all, staffId = "s2", now = instant(6), isToday = false)

        assertEquals(listOf("a2:Upcoming", "a1:Upcoming"), everyone.describe())
        assertNull("several masters: no common working hours", everyone.workingHours)
        assertEquals(listOf("a2:Upcoming", "free 10:00-13:00", "break 13:00-14:00", "free 14:00-18:00"), second.describe())
    }

    @Test
    fun dayOffAndEmptyDay() {
        val dayOff = CalendarDay(date, listOf(StaffDay("s1", emptyList(), emptyList(), emptyList())))

        val timeline = buildTimeline(dayOff, staffId = null, now = instant(6), isToday = true)

        assertTrue(timeline.isDayOff)
        assertTrue(timeline.isEmpty)
        val evening = buildTimeline(day(), staffId = null, now = instant(19), isToday = true)
        assertTrue("only breaks left: nothing to show", evening.isEmpty)
        assertEquals(false, evening.isDayOff)
    }

    @Test
    fun freeStepRoundsUpToFiveMinutes() {
        val timeline = buildTimeline(day(), staffId = null, now = Instant.parse("2026-12-07T07:00:01Z"), isToday = true)

        assertEquals("free 09:05-13:00", timeline.describe()[1])
    }
}
