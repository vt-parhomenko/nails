package ua.nails.feature.widget

import java.time.Instant
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Cached
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Session
import ua.nails.core.model.StaffDay
import ua.nails.core.model.StaffMember
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.testing.TestCalendar
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.testing.TestCalendar.appointment

class ScheduleWidgetStateTest {
    private val today = LocalDate.of(2026, 12, 7)
    private val tomorrow = today.plusDays(1)

    /** 10:30 in Kyiv: the 09:00 appointment is over, 11:00 is ahead. */
    private val now = today.atTime(10, 30).atZone(KYIV).toInstant()
    private val loadedAt = Instant.parse("2026-12-07T08:15:00Z")
    private val solo = Session(userName = "Олена", tenantName = "Студія", timeZone = KYIV, key = "k1")

    private fun cache(vararg days: CalendarDay, at: Instant = loadedAt) = days.associate { it.date to Cached(it, at) }

    @Test
    fun signedOutShowsNothingButTheSignIn() {
        val state = scheduleWidgetState(null, ScheduleWidgetMode.Today, cache(TestCalendar.day(today, appointment("a1", today, 9))), now)

        assertEquals(ScheduleWidgetState.SignedOut, state)
    }

    @Test
    fun todayListsAppointmentsAndFreeTimeFromNow() {
        val day = TestCalendar.day(
            today,
            appointment("a1", today, 9, client = "Ірина"),
            appointment("a2", today, 11, client = "Олена", services = listOf("Манікюр", "Дизайн"), status = AppointmentStatus.Pending),
        )

        val state = scheduleWidgetState(solo, ScheduleWidgetMode.Today, cache(day), now) as ScheduleWidgetState.Day

        assertEquals(today, state.date)
        assertTrue(state.loaded)
        assertFalse(state.dayOff)
        assertEquals(loadedAt, state.updatedAt)
        // 09:00 (over), free 10:30–11:00, 11:00, free 12:15–13:00 (after the 15 min buffer), free 14:00–18:00.
        assertEquals(
            listOf("a1", "free 10:30", "a2", "free 12:15", "free 14:00"),
            state.rows.map { it.label() },
        )
        val past = state.rows[0] as DayRow.Booked
        assertTrue("09:00 is over", past.past)
        val next = state.rows[2] as DayRow.Booked
        assertFalse(next.past)
        assertEquals("Олена", next.clientName)
        assertEquals(listOf("Манікюр", "Дизайн"), next.services)
        assertEquals(AppointmentStatus.Pending, next.status)
        assertNull("one master: no names", next.masterName)
    }

    @Test
    fun tomorrowIsTheNextDayWithAllItsFreeTime() {
        val state = scheduleWidgetState(
            solo,
            ScheduleWidgetMode.Tomorrow,
            cache(TestCalendar.day(today), TestCalendar.day(tomorrow, appointment("b1", tomorrow, 10))),
            now,
        ) as ScheduleWidgetState.Day

        assertEquals(tomorrow, state.date)
        assertEquals(listOf("free 09:00", "b1", "free 11:15", "free 14:00"), state.rows.map { it.label() })
    }

    @Test
    fun aDayNotInTheCacheIsNotLoadedRatherThanEmpty() {
        val state = scheduleWidgetState(solo, ScheduleWidgetMode.Tomorrow, cache(TestCalendar.day(today)), now) as ScheduleWidgetState.Day

        assertFalse(state.loaded)
        assertTrue(state.rows.isEmpty())
        assertFalse(state.dayOff)
        assertNull(state.updatedAt)
    }

    @Test
    fun aDayOffHasNoFreeTime() {
        val dayOff = CalendarDay(today, listOf(StaffDay("s1", workIntervals = emptyList(), breaks = emptyList(), appointments = emptyList())))

        val state = scheduleWidgetState(solo, ScheduleWidgetMode.Today, cache(dayOff), now) as ScheduleWidgetState.Day

        assertTrue(state.loaded)
        assertTrue(state.dayOff)
        assertTrue(state.rows.isEmpty())
    }

    @Test
    fun aStudioOwnerWhoWorksSeesTheirOwnSchedule() {
        val owner = solo.copy(tenantUi = studio(MembershipRole.Owner, ownStaffId = "s1"))
        val day = TestCalendar.day(today, appointment("mine", today, 11), appointment("hers", today, 12, staffId = "s2", client = "Чужа"))

        val state = scheduleWidgetState(owner, ScheduleWidgetMode.Today, cache(day), now) as ScheduleWidgetState.Day

        assertEquals(listOf("free 10:30", "mine", "free 12:15", "free 14:00"), state.rows.map { it.label() })
    }

    @Test
    fun aStudioOwnerWithoutAScheduleSeesEveryMasterWithNamesAndNoFreeTime() {
        val owner = solo.copy(tenantUi = studio(MembershipRole.Owner, ownStaffId = null))
        val day = TestCalendar.day(today, appointment("a1", today, 11), appointment("a2", today, 12, staffId = "s2"))

        val state = scheduleWidgetState(owner, ScheduleWidgetMode.Today, cache(day), now) as ScheduleWidgetState.Day

        assertEquals(listOf("a1", "a2"), state.rows.map { it.label() })
        assertEquals(listOf("Олена", "Ірина"), state.rows.map { (it as DayRow.Booked).masterName })
    }

    @Test
    fun aStudioMasterSeesOnlyTheirOwnSchedule() {
        // The server sends a studio master only their own day; even if another master came, the widget would not show it.
        val master = solo.copy(tenantUi = studio(MembershipRole.Master, ownStaffId = "s2"))
        val day = TestCalendar.day(today, appointment("hers", today, 11), appointment("mine", today, 12, staffId = "s2"))

        val state = scheduleWidgetState(master, ScheduleWidgetMode.Week, cache(day), now) as ScheduleWidgetState.Week
        val dayState = scheduleWidgetState(master, ScheduleWidgetMode.Today, cache(day), now) as ScheduleWidgetState.Day

        assertEquals(1, state.days.first().appointments)
        assertEquals(listOf("mine"), dayState.rows.filterIsInstance<DayRow.Booked>().map { it.appointmentId })
    }

    @Test
    fun weekCountsAppointmentsAndOccupancyOfSevenDaysFromToday() {
        val dayOff = CalendarDay(today.plusDays(2), listOf(StaffDay("s1", emptyList(), emptyList(), emptyList())))
        val state = scheduleWidgetState(
            solo,
            ScheduleWidgetMode.Week,
            cacheOf(
                TestCalendar.day(today, appointment("a1", today, 9), appointment("a2", today, 11)),
                TestCalendar.day(tomorrow) to loadedAt.minusSeconds(3600),
                dayOff,
            ),
            now,
        ) as ScheduleWidgetState.Week

        assertEquals((0L..6L).map { today.plusDays(it) }, state.days.map { it.date })
        val first = state.days[0]
        assertEquals(2, first.appointments)
        // Two hours booked of eight working hours (09–13, 14–18); buffers do not count.
        assertEquals(480L, first.workMinutes)
        assertEquals(120L, first.bookedMinutes)
        assertEquals(0.25f, first.occupancy!!, 0.001f)
        assertEquals(0f, state.days[1].occupancy!!, 0.001f)
        assertTrue(state.days[2].dayOff)
        assertNull("no working time — no share", state.days[2].occupancy)
        assertFalse(state.days[3].loaded)
        assertNull(state.days[3].occupancy)
        assertEquals("the oldest load of the shown days", loadedAt.minusSeconds(3600), state.updatedAt)
    }

    @Test
    fun theDateIsTheTenantsNotTheDevices() {
        // 23:30 UTC on Dec 6 is already Dec 7 in Kyiv.
        val lateUtc = Instant.parse("2026-12-06T23:30:00Z")

        val state = scheduleWidgetState(solo, ScheduleWidgetMode.Today, cache(TestCalendar.day(today)), lateUtc) as ScheduleWidgetState.Day

        assertEquals(today, state.date)
    }

    @Test
    fun modeKeysAreStable() {
        assertEquals(listOf("today", "tomorrow", "week"), ScheduleWidgetMode.entries.map { it.key })
        assertEquals(ScheduleWidgetMode.Today, ScheduleWidgetMode.fromKey(null))
        assertEquals(ScheduleWidgetMode.Today, ScheduleWidgetMode.fromKey("month"))
        assertEquals(ScheduleWidgetMode.Week, ScheduleWidgetMode.fromKey("week"))
    }

    private fun studio(role: MembershipRole, ownStaffId: String?) = TenantUi(
        mode = TenantMode.Studio,
        role = role,
        ownStaffId = ownStaffId,
        staff = listOf(StaffMember("s1", "Олена"), StaffMember("s2", "Ірина")),
    )

    /** Days loaded at [loadedAt], or `day to instant` for another load time. */
    private fun cacheOf(vararg items: Any): Map<LocalDate, Cached<CalendarDay>> = items.associate { item ->
        when (item) {
            is CalendarDay -> item.date to Cached(item, loadedAt)
            is Pair<*, *> -> (item.first as CalendarDay).date to Cached(item.first as CalendarDay, item.second as Instant)
            else -> error("unexpected $item")
        }
    }

    private fun DayRow.label(): String = when (this) {
        is DayRow.Booked -> appointmentId
        is DayRow.Free -> "free " + start.atZoneSameInstant(KYIV).toLocalTime().toString()
    }
}
