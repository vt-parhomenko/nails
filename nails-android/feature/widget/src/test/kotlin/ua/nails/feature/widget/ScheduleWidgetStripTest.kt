package ua.nails.feature.widget

import android.content.Context
import androidx.compose.runtime.Composable
import androidx.compose.ui.unit.Dp
import androidx.glance.GlanceTheme
import androidx.glance.appwidget.testing.unit.hasStartActivityClickAction
import androidx.glance.appwidget.testing.unit.runGlanceAppWidgetUnitTest
import androidx.glance.testing.unit.hasAnyDescendant
import androidx.glance.testing.unit.hasContentDescription
import androidx.glance.testing.unit.hasText
import androidx.glance.testing.unit.hasTextEqualTo
import androidx.test.core.app.ApplicationProvider
import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.time.LocalTime
import java.time.OffsetDateTime
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import ua.nails.core.designsystem.theme.NailsWidgetTokens
import ua.nails.core.model.Appearance
import ua.nails.core.model.Cached
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.GridTile
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.NotOfferedReason
import ua.nails.core.model.SeatState
import ua.nails.core.model.Session
import ua.nails.core.model.StaffDay
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.model.daySummary
import ua.nails.core.model.slotGrid
import ua.nails.core.testing.TestDemoDay
import ua.nails.core.testing.TestDemoDay.GRID_DAY
import ua.nails.core.testing.TestDemoDay.KYIV
import ua.nails.core.testing.TestDemoDay.QUIET_DAY
import ua.nails.core.testing.TestDemoDay.STAFF_ID
import ua.nails.core.testing.TestDemoDay.only

/**
 * The strip of the day in the widget (plan 1.4.13) on the demo account's real answers (`TestDemoDay`): the day
 * screen's grid with the same states, from the calendar cache and the kept GET /calendar/slots only.
 */
class ScheduleWidgetStripStateTest {
    /** 01:30 in Kyiv on 2026-12-07, 16 minutes after the answers were recorded: tomorrow is [QUIET_DAY]. */
    private val now = Instant.parse("2026-12-06T23:30:00Z")
    private val loadedAt = Instant.parse("2026-12-06T23:14:00Z")
    private val solo = Session(userName = "Олена", tenantName = "Демо", timeZone = KYIV, key = "k1")
    private val cache = TestDemoDay.calendar.mapValues { Cached(it.value, loadedAt) }
    private val kept = mapOf(QUIET_DAY to TestDemoDay.slots.only(QUIET_DAY))

    private fun tomorrow(
        slots: Map<LocalDate, CalendarSlots> = kept,
        at: Instant = now,
        session: Session = solo,
        days: Map<LocalDate, Cached<CalendarDay>> = cache,
    ) = scheduleWidgetState(session, ScheduleWidgetMode.Tomorrow, days, at, slots) as ScheduleWidgetState.Day

    @Test
    fun theStripHasTheTilesAndStatesOfTheDayScreen() {
        val state = tomorrow()

        val strip = state.strips.single()
        assertEquals(STAFF_ID, strip.staffId)
        assertNull("one master: no name above the strip", strip.masterName)
        // Exactly the grid the day screen builds from the same answers.
        val day = TestDemoDay.calendar.getValue(QUIET_DAY).staff.single()
        val screen = day.slotGrid(QUIET_DAY, KYIV, TestDemoDay.slots.day(STAFF_ID, QUIET_DAY), now)
        assertEquals(screen, strip.grid)
        assertTrue(strip.grid.hasSlotStates)
        val seats = strip.grid.tiles.filterIsInstance<GridTile.Seat>()
        assertTrue("open for clients: $seats", seats.any { it.state == SeatState.Open })
        assertTrue("held back by compaction: $seats", seats.any { it.state == SeatState.NotOpen && it.reason == NotOfferedReason.Compaction })
        assertEquals(3, strip.grid.tiles.count { it is GridTile.Booked })
        assertEquals(daySummary(listOf(day), listOf(screen), now).openForClients, state.openForClients)
        assertEquals(seats.count { it.state == SeatState.Open }, state.openForClients)
    }

    @Test
    fun anOldAnswerOrOneForAnotherVersionKeepsTheSeatsWithoutStates() {
        val late = tomorrow(at = now.plus(WIDGET_SLOTS_MAX_AGE).plus(Duration.ofMinutes(1)))
        val otherVersion = tomorrow(slots = kept.mapValues { it.value.copy(calendarVersion = it.value.calendarVersion - 1) })

        for (state in listOf(late, otherVersion)) {
            val grid = state.strips.single().grid
            assertFalse(grid.hasSlotStates)
            assertNull(state.openForClients)
            val seats = grid.tiles.filterIsInstance<GridTile.Seat>()
            assertTrue("$seats", seats.isNotEmpty() && seats.all { it.state == SeatState.Unknown || it.state == SeatState.Past })
            assertEquals("the last known step: a 45 min cell", 45, grid.cellMinutes)
        }
    }

    @Test
    fun nothingKeptGivesSeatsWithoutStatesToo() {
        val state = tomorrow(slots = emptyMap())

        assertFalse(state.strips.single().grid.hasSlotStates)
        assertNull(state.openForClients)
    }

    @Test
    fun noStripForADayNotLoadedOrWhollyOff() {
        assertTrue(tomorrow(days = emptyMap()).strips.isEmpty())

        val off = CalendarDay(QUIET_DAY, listOf(StaffDay(STAFF_ID, emptyList(), emptyList(), emptyList())), calendarVersion = 23)
        val state = tomorrow(days = mapOf(QUIET_DAY to Cached(off, loadedAt)))
        assertTrue(state.strips.isEmpty())
        assertTrue(state.dayOff)
        assertNull(state.openForClients)
    }

    @Test
    fun aStudioOwnerWithoutASchedulePicksAStripPerMasterWithNames() {
        val owner = solo.copy(tenantUi = TenantUi(mode = TenantMode.Studio, role = MembershipRole.Owner, staff = TestDemoDay.STUDIO_STAFF))
        val state = tomorrow(
            session = owner,
            days = TestDemoDay.studioCalendar.mapValues { Cached(it.value, loadedAt) },
            slots = mapOf(QUIET_DAY to TestDemoDay.studioSlots.only(QUIET_DAY)),
        )

        assertEquals(listOf("Олена", "Марія"), state.strips.map { it.masterName })
        assertTrue(state.strips.all { it.grid.hasSlotStates })
    }

    @Test
    fun aMasterOfTheStudioSeesOnlyTheirOwnStrip() {
        val master = solo.copy(
            tenantUi = TenantUi(mode = TenantMode.Studio, role = MembershipRole.Master, ownStaffId = TestDemoDay.STUDIO_STAFF[1].id),
        )
        val state = tomorrow(
            session = master,
            days = TestDemoDay.studioCalendar.mapValues { Cached(it.value, loadedAt) },
            slots = mapOf(QUIET_DAY to TestDemoDay.studioSlots.only(QUIET_DAY)),
        )

        assertEquals(listOf(TestDemoDay.STUDIO_STAFF[1].id), state.strips.map { it.staffId })
    }

    @Test
    fun theStripLayoutTakesAsManyCellsAsFit() {
        assertEquals(3, StripLayout.of(NailsWidgetTokens.compactSize.width, 1f).columns)
        assertEquals(5, StripLayout.of(NailsWidgetTokens.regularSize.width, 1f).columns)
        assertEquals(6, StripLayout.of(NailsWidgetTokens.wideSize.width, 1f).columns)
        assertEquals(8, StripLayout.of(NailsWidgetTokens.widestSize.width, 1f).columns)
        assertEquals("a larger font, wider cells", 4, StripLayout.of(NailsWidgetTokens.regularSize.width, 1.15f).columns)
        assertEquals("Glance draws ten children in a row at most", MAX_STRIP_COLUMNS, StripLayout.of(Dp(1000f), 1f).columns)
        val layout = StripLayout.of(NailsWidgetTokens.regularSize.width, 1f)
        assertEquals("the cells fill the width", NailsWidgetTokens.regularSize.width - NailsWidgetTokens.padding * 2, layout.width(layout.columns))
    }
}

/** The strip drawn by Glance: texts, TalkBack descriptions and where each tap leads. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "uk")
class ScheduleWidgetStripContentTest {
    private val context = ApplicationProvider.getApplicationContext<Context>()
    private val solo = Session(userName = "Олена", tenantName = "Демо", timeZone = KYIV, key = "k1")

    /** 10:00 in Kyiv the day before [GRID_DAY]: nine appointments, a break and two holes tomorrow. */
    private val now = Instant.parse("2026-12-09T08:00:00Z")
    private val cache = TestDemoDay.calendar.mapValues { Cached(it.value, now) }
    private val fresh = mapOf(GRID_DAY to TestDemoDay.slots.only(GRID_DAY).copy(asOf = OffsetDateTime.parse("2026-12-09T09:55:00+02:00")))

    private fun busyDay(slots: Map<LocalDate, CalendarSlots> = fresh) =
        scheduleWidgetState(solo, ScheduleWidgetMode.Tomorrow, cache, now, slots)

    @Test
    fun seatsAppointmentsAndTheBreakLeadWhereTheDayScreenLeads() = runGlanceAppWidgetUnitTest {
        setContext(context)
        setAppWidgetSize(NailsWidgetTokens.wideSize)
        provideComposable { Themed { ScheduleWidgetContent(busyDay(), FakeLinks) } }

        // The free 45 minutes at 11:30 is a seat open for clients: a new appointment at its time for its master.
        onNode(hasAnyDescendant(hasTextEqualTo("11:30")) and hasStartActivityClickAction(FakeLinks.book(context, GRID_DAY, LocalTime.of(11, 30), STAFF_ID)))
            .assertExists()
        onNode(hasContentDescription("11:30, Відкритий для клієнтів")).assertExists()
        // An appointment opens itself; the first name on a one-cell tile, everything for TalkBack.
        val olena = TestDemoDay.calendar.getValue(GRID_DAY).appointments.first()
        onNode(hasAnyDescendant(hasTextEqualTo("Олена")) and hasStartActivityClickAction(FakeLinks.appointment(context, olena.id))).assertExists()
        onNode(hasContentDescription("09:00–09:45, Олена")).assertExists()
        // The break and the 15 minutes where nothing fits.
        onNode(hasContentDescription("13:00–14:00, Перерва") and hasStartActivityClickAction(FakeLinks.day(context, GRID_DAY))).assertExists()
        onNode(hasTextEqualTo("15 хв")).assertExists()
        onNode(hasTextEqualTo("Відкрито для клієнтів: 1")).assertExists()
    }

    @Test
    fun withoutFreshStatesTheStripSaysWhereToSeeThem() = runGlanceAppWidgetUnitTest {
        setContext(context)
        setAppWidgetSize(NailsWidgetTokens.regularSize)
        provideComposable { Themed { ScheduleWidgetContent(busyDay(slots = emptyMap()), FakeLinks) } }

        onNode(hasText("Які вікна відкриті для клієнтів, видно в застосунку")).assertExists()
        onAllNodes(hasText("Відкрито для клієнтів:")).assertCountEquals(0)
        // Still a free seat: a tap books it.
        onNode(hasContentDescription("11:30, Вільно") and hasStartActivityClickAction(FakeLinks.book(context, GRID_DAY, LocalTime.of(11, 30), STAFF_ID)))
            .assertExists()
    }

    @Composable
    private fun Themed(content: @Composable () -> Unit) = GlanceTheme(colors = widgetColors(Appearance()), content = content)
}
