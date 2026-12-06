package ua.nails.feature.stats

import java.io.IOException
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.ZoneOffset
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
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
import ua.nails.core.network.ApiResult
import ua.nails.core.testing.FakeRefreshCoordinator
import ua.nails.core.testing.FakeSessionRepository
import ua.nails.core.testing.FakeStatsRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestLanding
import ua.nails.core.ui.error.UserError

class StatsViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val stats = FakeStatsRepository()
    private val refreshes = FakeRefreshCoordinator()

    /** Monday 2026-12-07, 10:00 in Kyiv; 2026-12-06 is still Sunday in UTC at that moment only before 22:00. */
    private val clock = Clock.fixed(Instant.parse("2026-12-07T08:00:00Z"), ZoneOffset.UTC)
    private val studioOwner = TenantUi(TenantMode.Studio, MembershipRole.Owner, "s1", listOf(StaffMember("s1", "Олена"), StaffMember("s2", "Ірина")))

    private fun viewModel(tenantUi: TenantUi = TenantUi.Solo) = StatsViewModel(
        stats,
        FakeSessionRepository(Session("Олена", "Демо", ZoneId.of("Europe/Kyiv"), tenantUi = tenantUi, key = "k")),
        refreshes,
        clock,
    )

    @Test
    fun opensOnThisMonthOfTheTenantsCalendar() {
        val vm = viewModel()

        val state = vm.state.value
        assertEquals(StatsPeriod.Month, state.period)
        assertEquals(LocalDate.of(2026, 12, 1), state.start)
        assertEquals(LocalDate.of(2026, 12, 31), state.end)
        assertTrue(state.isCurrent)
        assertEquals(listOf(Triple(LocalDate.of(2026, 12, 1), LocalDate.of(2026, 12, 31), null)), stats.calls)
        assertEquals(22, state.shown?.appointments?.total)
    }

    @Test
    fun weeksAndYearsAndTheArrows() {
        val vm = viewModel()

        vm.selectPeriod(StatsPeriod.Week)
        assertEquals(Triple(LocalDate.of(2026, 12, 7), LocalDate.of(2026, 12, 13), null), stats.calls.last())
        vm.next()
        assertEquals("no future period beyond the current one", 2, stats.calls.size)
        vm.previous()
        assertEquals(Triple(LocalDate.of(2026, 11, 30), LocalDate.of(2026, 12, 6), null), stats.calls.last())
        assertFalse(vm.state.value.isCurrent)
        vm.next()
        assertTrue(vm.state.value.isCurrent)

        vm.selectPeriod(StatsPeriod.Year)
        assertEquals(Triple(LocalDate.of(2026, 1, 1), LocalDate.of(2026, 12, 31), null), stats.calls.last())
        vm.previous()
        assertEquals(Triple(LocalDate.of(2025, 1, 1), LocalDate.of(2025, 12, 31), null), stats.calls.last())
    }

    @Test
    fun theStudioOwnerNarrowsItToOneMaster() {
        val vm = viewModel(studioOwner)

        vm.selectStaff("s2")
        assertEquals("s2", stats.calls.last().third)
        assertEquals("s2", vm.state.value.shown?.staffId)
        vm.selectStaff(null)
        assertNull(stats.calls.last().third)
    }

    @Test
    fun aChangeOfItsDatesReloadsTheVisibleScreenOnly() = runTest {
        val vm = viewModel()
        vm.onVisible()
        val calls = stats.calls.size

        refreshes.emit(RefreshSignal(RefreshReason.Realtime, RefreshScope.Calendar(LocalDate.of(2027, 1, 5), LocalDate.of(2027, 1, 5))))
        assertEquals("another month", calls, stats.calls.size)
        refreshes.emit(RefreshSignal(RefreshReason.Realtime, RefreshScope.Calendar(LocalDate.of(2026, 12, 20), LocalDate.of(2026, 12, 20))))
        assertEquals(calls + 1, stats.calls.size)

        vm.onHidden()
        refreshes.emit(RefreshSignal(RefreshReason.Foreground))
        assertEquals(calls + 1, stats.calls.size)
        assertEquals("credits are read when the screen shows", 1, stats.usageCalls)
        assertEquals(72, vm.state.value.usage?.remainingPercent)
    }

    @Test
    fun aFailureKeepsTheLastNumbers() {
        val vm = viewModel()
        stats.summaryFor = { _, _, _ -> ApiResult.Failure(ApiError.Network(IOException("offline"))) }

        vm.previous()

        val state = vm.state.value
        assertEquals(UserError.Network, state.error)
        assertEquals("the December numbers are still there", LocalDate.of(2026, 12, 1), state.summary?.from)
        assertNull("but they are not November's", state.shown)
    }

    @Test
    fun withoutCreditsTheCardIsNotShown() {
        stats.usageResult = ApiResult.Failure(ApiError.Http(404, null))
        val vm = viewModel()
        vm.onVisible()
        assertNull(vm.state.value.usage)
        assertEquals(TestLanding.stats().sources.size, vm.state.value.shown?.sources?.size)
    }
}
