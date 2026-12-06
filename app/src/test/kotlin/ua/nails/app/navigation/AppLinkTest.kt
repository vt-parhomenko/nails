package ua.nails.app.navigation

import androidx.compose.runtime.mutableStateOf
import androidx.navigation3.runtime.NavBackStack
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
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
    }
}
