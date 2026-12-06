package ua.nails.core.model

import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The day grid of plan 1.4.13: cells, seats, long appointments, breaks, outside hours, day off, midnight, rows. */
class SlotGridTest {
    private val kyiv = ZoneId.of("Europe/Kyiv")
    private val date = LocalDate.of(2026, 12, 10)

    /** Before the day: nothing is past. */
    private val morning = Instant.parse("2026-12-09T20:00:00Z")

    private fun at(hour: Int, minute: Int = 0, day: LocalDate = date): OffsetDateTime = day.atTime(hour, minute).atZone(kyiv).toOffsetDateTime()

    private fun span(from: OffsetDateTime, to: OffsetDateTime) = TimeSpan(from, to)

    private fun appointment(
        id: String,
        start: OffsetDateTime,
        end: OffsetDateTime,
        bufferAfter: Int = 0,
        status: AppointmentStatus = AppointmentStatus.Confirmed,
    ) = CalendarAppointment(id, "s1", status, start, end, 0, bufferAfter, "Клієнтка $id", listOf("Манікюр"))

    private fun staffDay(
        work: List<TimeSpan> = listOf(span(at(9), at(13)), span(at(14), at(18))),
        breaks: List<TimeSpan> = listOf(span(at(13), at(14))),
        appointments: List<CalendarAppointment> = emptyList(),
    ) = StaffDay("s1", work, breaks, appointments)

    private fun slot(start: OffsetDateTime, minutes: Long = 45, offered: Boolean = true, reason: NotOfferedReason? = null) =
        FreeSlot(start, start.plusMinutes(minutes), offered, if (offered) null else reason ?: NotOfferedReason.Compaction)

    private fun slotDay(step: Int?, vararg slots: FreeSlot) = StaffSlotDay(date, step, slots.toList())

    private fun GridTile.describe(): String {
        val time = "${start.toLocalTime()}–${end.toLocalTime()}"
        return when (this) {
            is GridTile.Booked -> "booked ${appointment.id} $time ×$cells" + if (outsideHours) " outside" else ""
            is GridTile.Break -> "break $time ×$cells"
            is GridTile.Off -> "off $time ×$cells"
            is GridTile.Seat -> "seat ${start.toLocalTime()} $state" + (reason?.let { " $it" } ?: "")
            is GridTile.Gap -> "gap $time" + if (past) " past" else ""
        }
    }

    @Test
    fun seatsComeFromTheServerBetweenAppointmentsAndTheBreak() {
        // The demo day of the fixtures: back to back express manicures, a free 45 minutes at 11:30, 15 at 15:30.
        val day = staffDay(
            appointments = listOf(
                appointment("a", at(9), at(9, 45)),
                appointment("b", at(9, 45), at(10, 45)),
                appointment("c", at(10, 45), at(11, 30)),
                appointment("d", at(12, 15), at(13)),
                appointment("e", at(14), at(15, 30)),
                appointment("f", at(15, 45), at(18)),
            ),
        )
        val grid = day.slotGrid(date, kyiv, slotDay(45, slot(at(11, 30))), morning)

        assertEquals(45, grid.cellMinutes)
        assertTrue(grid.hasSlotStates)
        assertFalse(grid.isDayOff)
        assertEquals(
            listOf(
                "booked a 09:00–09:45 ×1",
                "booked b 09:45–10:45 ×1",
                "booked c 10:45–11:30 ×1",
                "seat 11:30 Open",
                "booked d 12:15–13:00 ×1",
                "break 13:00–14:00 ×1",
                "booked e 14:00–15:30 ×2",
                "gap 15:30–15:45",
                "booked f 15:45–18:00 ×3",
            ),
            grid.tiles.map { it.describe() },
        )
    }

    @Test
    fun aLongAppointmentTakesCellsByItsLengthWithTheBuffer() {
        val day = staffDay(appointments = listOf(appointment("long", at(10), at(11, 30), bufferAfter = 15)))
        val grid = day.slotGrid(date, kyiv, slotDay(30, slot(at(9), 30), slot(at(9, 30), 30), slot(at(11, 45), 30)), morning)

        val booked = grid.tiles.filterIsInstance<GridTile.Booked>().single()
        assertEquals("the block ends with its buffer", at(11, 45), booked.end)
        assertEquals("105 minutes in cells of 30", 4, booked.cells)
        assertEquals(listOf(at(9), at(9, 30), at(11, 45)), grid.tiles.filterIsInstance<GridTile.Seat>().take(3).map { it.start })
    }

    @Test
    fun overlappingSlotsAreSeparateSeatsAndReasonsStay() {
        val day = staffDay(work = listOf(span(at(9), at(10))), breaks = emptyList())
        val grid = day.slotGrid(
            date,
            kyiv,
            slotDay(45, slot(at(9), offered = false, reason = NotOfferedReason.Compaction), slot(at(9, 15), offered = true)),
            morning,
        )

        assertEquals(listOf("seat 09:00 NotOpen Compaction", "seat 09:15 Open"), grid.tiles.map { it.describe() })
        assertEquals("a seat ends where the next starts", at(9, 15), grid.tiles.first().end)
    }

    @Test
    fun aBreakIsABreakAndATimeWithoutWorkIsOff() {
        val withoutBreak = staffDay(breaks = emptyList())
        val grid = withoutBreak.slotGrid(date, kyiv, slotDay(60), morning)

        assertEquals(listOf("off 13:00–14:00 ×1"), grid.tiles.filterIsInstance<GridTile.Off>().map { it.describe() })
        assertEquals(
            "free time with no slots of the server is a gap",
            listOf("gap 09:00–13:00", "off 13:00–14:00 ×1", "gap 14:00–18:00"),
            grid.tiles.map { it.describe() },
        )
        assertEquals(listOf("break 13:00–14:00 ×1"), staffDay().slotGrid(date, kyiv, slotDay(60), morning).tiles.filterIsInstance<GridTile.Break>().map { it.describe() })
    }

    @Test
    fun anAppointmentOutsideTheScheduleWidensTheDayAndIsMarked() {
        val day = staffDay(work = listOf(span(at(9), at(18))), breaks = emptyList(), appointments = listOf(appointment("late", at(18, 30), at(19, 30))))
        val grid = day.slotGrid(date, kyiv, null, morning, stepMinutes = 60)

        assertEquals(listOf("off 18:00–18:30 ×1", "booked late 18:30–19:30 ×1 outside"), grid.tiles.takeLast(2).map { it.describe() })
        val night = day.copy(appointments = listOf(appointment("night", at(22), at(23)))).slotGrid(date, kyiv, null, morning, stepMinutes = 60)
        assertEquals("four hours off take two cells", "off 18:00–22:00 ×2", night.tiles.first { it is GridTile.Off }.describe())
        val inside = staffDay(appointments = listOf(appointment("in", at(10), at(11))))
            .slotGrid(date, kyiv, null, morning).tiles.filterIsInstance<GridTile.Booked>().single()
        assertFalse(inside.outsideHours)
        val overBreak = staffDay(appointments = listOf(appointment("over", at(12, 30), at(13, 30))))
            .slotGrid(date, kyiv, null, morning).tiles.filterIsInstance<GridTile.Booked>().single()
        assertTrue("an appointment over the break is outside the schedule", overBreak.outsideHours)
    }

    @Test
    fun aDayOffIsEmptyUnlessSomeoneIsBooked() {
        val off = staffDay(work = emptyList(), breaks = emptyList())
        val empty = off.slotGrid(date, kyiv, slotDay(45), morning)
        assertTrue(empty.isDayOff)
        assertTrue(empty.isEmpty)

        val booked = off.copy(appointments = listOf(appointment("sunday", at(11), at(12)))).slotGrid(date, kyiv, slotDay(45), morning)
        assertTrue(booked.isDayOff)
        assertEquals(listOf("booked sunday 11:00–12:00 ×1 outside"), booked.tiles.map { it.describe() })
    }

    @Test
    fun nothingCrossesMidnight() {
        val nextDay = date.plusDays(1)
        val day = staffDay(
            work = listOf(span(at(20), at(0, 0, nextDay))),
            breaks = emptyList(),
            appointments = listOf(appointment("night", at(23, 30), at(0, 30, nextDay))),
        )
        val grid = day.slotGrid(date, kyiv, null, morning, stepMinutes = 60)

        val midnight = nextDay.atStartOfDay(kyiv).toInstant()
        assertEquals(midnight, grid.tiles.last().end.toInstant())
        assertTrue(grid.tiles.all { !it.end.toInstant().isAfter(midnight) && !it.start.toInstant().isBefore(date.atStartOfDay(kyiv).toInstant()) })
        assertEquals("booked night 23:30–00:00 ×1", grid.tiles.last().describe())
    }

    @Test
    fun startsBeforeNowArePastWhateverTheServerSaidAndShortPastGapsToo() {
        val day = staffDay(appointments = listOf(appointment("a", at(10), at(11))))
        val now = at(11, 50).toInstant()
        val grid = day.slotGrid(
            date,
            kyiv,
            slotDay(60, slot(at(9), 60, offered = false, reason = NotOfferedReason.Past), slot(at(11), 60), slot(at(12), 60, offered = false, reason = NotOfferedReason.MinLead)),
            now,
        )

        assertEquals(
            listOf("seat 09:00 Past", "booked a 10:00–11:00 ×1", "seat 11:00 Past", "seat 12:00 NotOpen MinLead"),
            grid.tiles.take(4).map { it.describe() },
        )
        assertEquals(Phase.Past, grid.tiles.filterIsInstance<GridTile.Booked>().single().phase)
    }

    @Test
    fun withoutTheServerSeatsAreCutWithTheLastStepAndHaveNoState() {
        val day = staffDay(work = listOf(span(at(9), at(10, 45))), breaks = emptyList(), appointments = listOf(appointment("a", at(9, 45), at(10, 15))))
        val grid = day.slotGrid(date, kyiv, slots = null, now = morning, stepMinutes = 45, serviceMinutes = 45)

        assertFalse(grid.hasSlotStates)
        assertEquals(
            listOf("seat 09:00 Unknown", "booked a 09:45–10:15 ×1", "gap 10:15–10:45"),
            grid.tiles.map { it.describe() },
        )
        assertEquals("no step known: cells of 30", SlotGrid.DEFAULT_CELL_MINUTES, day.slotGrid(date, kyiv, null, morning).cellMinutes)
        assertEquals("long steps make cells of an hour", 60, day.slotGrid(date, kyiv, null, morning, stepMinutes = 90).cellMinutes)
        assertEquals("short steps make cells of 15 minutes", 15, day.slotGrid(date, kyiv, null, morning, stepMinutes = 10).cellMinutes)
    }

    @Test
    fun rowsFoldTilesLikeTextAndSplitALongOne() {
        val day = staffDay(work = listOf(span(at(9), at(12))), breaks = emptyList(), appointments = listOf(appointment("long", at(9, 30), at(11))))
        val grid = day.slotGrid(date, kyiv, slotDay(30, slot(at(9), 30), slot(at(11), 30), slot(at(11, 30), 30)), morning)

        val rows = grid.rows(columns = 2).map { row -> row.map { "${it.tile.describe().substringBefore(' ')}:${it.cells}" } }
        assertEquals("the long one starts a row and takes it whole", listOf(listOf("seat:1"), listOf("booked:2"), listOf("seat:1", "seat:1")), rows)
        assertEquals(listOf(listOf("seat:1", "booked:3"), listOf("seat:1", "seat:1")), grid.rows(4).map { row -> row.map { "${it.tile.describe().substringBefore(' ')}:${it.cells}" } })
        assertEquals("one row when it fits", 1, grid.rows(6).size)
    }

    @Test
    fun theSummaryCountsTheDayFromNow() {
        val day = staffDay(appointments = listOf(appointment("a", at(9), at(10)), appointment("b", at(15), at(16))))
        val now = at(9, 30).toInstant()
        val grid = day.slotGrid(date, kyiv, slotDay(60, slot(at(10), 60), slot(at(11), 60, offered = false), slot(at(16), 60)), now)

        val summary = daySummary(listOf(day), listOf(grid), now)
        assertEquals(2, summary.appointments)
        // 10–13 and 14–15 and 16–18: six hours.
        assertEquals(360L, summary.freeMinutes)
        assertEquals(span(at(10), at(13)), summary.nearestFree)
        assertEquals("s1", summary.nearestFreeStaffId)
        assertEquals(listOf(span(at(13), at(14))), summary.breaks)
        assertEquals(2, summary.openForClients)

        val unknown = daySummary(listOf(day), listOf(day.slotGrid(date, kyiv, null, now)), now)
        assertNull("not known without the server", unknown.openForClients)
    }
}
