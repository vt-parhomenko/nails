package ua.nails.feature.schedule

import java.io.IOException
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneOffset
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.data.refresh.RefreshReason
import ua.nails.core.data.refresh.RefreshScope
import ua.nails.core.data.refresh.RefreshSignal
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Session
import ua.nails.core.model.StaffMember
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.network.ApiError
import ua.nails.core.testing.FakeCalendarRepository
import ua.nails.core.testing.FakeRefreshCoordinator
import ua.nails.core.testing.FakeSessionRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestCalendar
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.ui.error.UserError

class WeekViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    // Wednesday 2026-12-09, 10:00 in Kyiv.
    private val clock = Clock.fixed(Instant.parse("2026-12-09T08:00:00Z"), ZoneOffset.UTC)
    private val monday = LocalDate.of(2026, 12, 7)
    private val sessions = FakeSessionRepository(Session("Олена", "Студія", KYIV))
    private val calendar = FakeCalendarRepository()
    private val refreshes = FakeRefreshCoordinator()

    private fun viewModel(date: LocalDate? = null) = WeekViewModel(date, sessions, calendar, refreshes, clock)

    private fun WeekViewModel.columns(monday: LocalDate) = (state.value.week(monday).content as WeekContent.Loaded).days

    @Test
    fun theWeekOfTodayIsAnchoredOnItsMondayAndLoadedWhole() {
        val vm = viewModel()
        assertEquals(monday, vm.state.value.anchor)

        vm.onWeekShown(monday)

        assertEquals(listOf(monday..monday.plusDays(6)), calendar.refreshCalls)
    }

    @Test
    fun aWeekOpenedForAnyDateStartsOnItsMonday() {
        assertEquals(monday.plusWeeks(2), viewModel(LocalDate.of(2026, 12, 26)).state.value.anchor)
    }

    @Test
    fun offlineTheLastLoadedWeekIsShownWithTheOldestLoadTime() {
        val older = Instant.parse("2026-12-08T09:00:00Z")
        calendar.seed(TestCalendar.day(monday, TestCalendar.appointment("a1", monday, 10)), at = older)
        calendar.seed(TestCalendar.day(monday.plusDays(1)), at = Instant.parse("2026-12-08T12:00:00Z"))
        calendar.failure = ApiError.Network(IOException("offline"))
        val vm = viewModel()

        vm.onWeekShown(monday)

        val columns = vm.columns(monday)
        assertEquals(7, columns.size)
        assertEquals(listOf("a1"), columns[0].appointments.map { it.id })
        assertTrue(columns[0].isLoaded)
        assertEquals("days never loaded are marked", false, columns[3].isLoaded)
        assertEquals(older, vm.state.value.week(monday).updatedAt)
    }

    @Test
    fun withoutCacheAFailureIsShown() {
        calendar.failure = ApiError.Network(IOException("offline"))
        val vm = viewModel()

        vm.onWeekShown(monday)

        assertEquals(WeekContent.Failed(UserError.Network), vm.state.value.week(monday).content)
    }

    @Test
    fun dayOffIsToldApartFromAnEmptyWorkingDay() {
        val sunday = monday.plusDays(6)
        calendar.server = mapOf(
            monday to TestCalendar.day(monday),
            sunday to TestCalendar.day(sunday).let { day -> day.copy(staff = day.staff.map { it.copy(workIntervals = emptyList(), breaks = emptyList()) }) },
        )
        val vm = viewModel()

        vm.onWeekShown(monday)

        assertEquals(false, vm.columns(monday)[0].isDayOff)
        assertEquals(true, vm.columns(monday)[6].isDayOff)
    }

    @Test
    fun visibleWeekReloadsOnSignalsForItsDatesOnly() {
        val vm = viewModel()
        vm.onVisible()
        vm.onWeekShown(monday)

        refreshes.emit(RefreshSignal(RefreshReason.Realtime, RefreshScope.Calendar(monday.plusWeeks(1), monday.plusWeeks(1))))
        assertEquals(1, calendar.refreshCalls.size)
        refreshes.emit(RefreshSignal(RefreshReason.Realtime, RefreshScope.Calendar(monday.plusDays(4), null)))
        assertEquals(2, calendar.refreshCalls.size)

        vm.onHidden()
        refreshes.emit(RefreshSignal(RefreshReason.Reconnected))
        assertEquals(2, calendar.refreshCalls.size)
    }

    @Test
    fun studioOwnerSeesOneMasterInEveryColumn() {
        val staff = listOf(StaffMember("s1", "Олена"), StaffMember("s2", "Ірина"))
        sessions.state.value = Session("Олена", "Студія", KYIV, tenantUi = TenantUi(TenantMode.Studio, MembershipRole.Owner, "s1", staff))
        calendar.server = mapOf(
            monday to TestCalendar.day(monday, TestCalendar.appointment("a1", monday, 10, staffId = "s1"), TestCalendar.appointment("a2", monday, 12, staffId = "s2")),
        )
        val vm = viewModel()
        vm.onWeekShown(monday)
        assertEquals(listOf("a1", "a2"), vm.columns(monday)[0].appointments.map { it.id })

        vm.selectStaff("s2")

        assertEquals(listOf("a2"), vm.columns(monday)[0].appointments.map { it.id })
    }
}
