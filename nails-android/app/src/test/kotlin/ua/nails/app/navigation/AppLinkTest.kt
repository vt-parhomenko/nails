package ua.nails.app.navigation

import androidx.compose.runtime.mutableStateOf
import androidx.navigation3.runtime.NavBackStack
import java.time.LocalDate
import java.time.LocalTime
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import ua.nails.core.ui.navigation.AppointmentFormKey
import ua.nails.core.ui.navigation.AppointmentKey
import ua.nails.feature.schedule.DayKey
import ua.nails.feature.schedule.TodayKey
import ua.nails.feature.schedule.WeekKey
import ua.nails.feature.settings.MoreKey

class AppLinkTest {
    private val id = "01a24bff-8bd5-73ba-81cf-ed77ebcf34b1"

    @Test
    fun onlyWellFormedLinksAreAccepted() {
        assertEquals(AppLink.Appointment(id), AppLink.parse("appointment", id.uppercase(), null))
        assertEquals(AppLink.Day(LocalDate.of(2026, 12, 8)), AppLink.parse("day", null, "2026-12-08"))
        assertEquals(AppLink.Week(LocalDate.of(2026, 12, 8)), AppLink.parse("week", null, "2026-12-08"))
        assertNull(AppLink.parse("appointment", "../../etc", null))
        assertNull(AppLink.parse("day", null, "tomorrow"))
        assertNull(AppLink.parse("settings", id, "2026-12-08"))
        assertNull(AppLink.parse(null, id, null))
    }

    @Test
    fun aSeatOfTheWidgetStripBooksItsTimeForItsMaster() {
        val date = LocalDate.of(2026, 12, 10)
        assertEquals(AppLink.Book(date, LocalTime.of(11, 30), id), AppLink.parse("book", null, "2026-12-10", "11:30", id.uppercase()))
        assertNull(AppLink.parse("book", null, "2026-12-10", "25:00", id))
        assertNull(AppLink.parse("book", null, "2026-12-10", "11:30", "../staff"))
        assertNull(AppLink.parse("book", null, null, "11:30", id))
        assertNull(AppLink.parse("book", null, "2026-12-10", null, id))
    }

    @Test
    fun linkOpensOnTheStartTabOverItsRoot() {
        val state = AppNavigationState(
            stacks = mapOf(
                TopLevelDestination.Today to NavBackStack(TodayKey, WeekKey("2026-12-07")),
                TopLevelDestination.More to NavBackStack(MoreKey),
            ),
            currentTab = mutableStateOf(TopLevelDestination.More),
        )

        state.open(AppLink.Appointment(id))
        assertEquals(TopLevelDestination.Today, state.currentTab)
        assertEquals(listOf(TodayKey, AppointmentKey(id)), state.stacks.getValue(TopLevelDestination.Today).toList())

        state.open(AppLink.Day(LocalDate.of(2026, 12, 9)))
        assertEquals(listOf(TodayKey, DayKey("2026-12-09")), state.stacks.getValue(TopLevelDestination.Today).toList())
        assertEquals("other tabs keep their stacks", listOf(MoreKey), state.stacks.getValue(TopLevelDestination.More).toList())

        state.open(AppLink.Book(LocalDate.of(2026, 12, 10), LocalTime.of(11, 30), id))
        assertEquals(
            "the form over the day it books",
            listOf(TodayKey, DayKey("2026-12-10"), AppointmentFormKey(date = "2026-12-10", time = "11:30", staffId = id)),
            state.stacks.getValue(TopLevelDestination.Today).toList(),
        )
    }
}
