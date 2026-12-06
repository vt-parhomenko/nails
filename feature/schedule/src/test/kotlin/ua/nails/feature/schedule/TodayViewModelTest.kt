package ua.nails.feature.schedule

import app.cash.turbine.test
import java.io.IOException
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.ZoneOffset
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.data.refresh.RefreshReason
import ua.nails.core.data.refresh.RefreshScope
import ua.nails.core.data.refresh.RefreshSignal
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Session
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.network.ApiError
import ua.nails.core.testing.FakeCalendarRepository
import ua.nails.core.testing.FakeRefreshCoordinator
import ua.nails.core.testing.FakeSessionRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestCalendar
import ua.nails.core.ui.error.UserError

class TodayViewModelTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val kyiv = ZoneId.of("Europe/Kyiv")

    // 2026-12-06 23:30 in Kyiv is still the 6th there but already 21:30 UTC: "today" must follow the tenant zone.
    private val clock = Clock.fixed(Instant.parse("2026-12-06T21:30:00Z"), ZoneOffset.UTC)
    private val today = LocalDate.of(2026, 12, 6)
    private val tomorrow = today.plusDays(1)
    private val sessions = FakeSessionRepository(Session("Олена", "Студія", kyiv))
    private val calendar = FakeCalendarRepository()
    private val refreshes = FakeRefreshCoordinator()

    private fun viewModel() = TodayViewModel(sessions, calendar, refreshes, clock)

    private fun TodayViewModel.appointmentIds(date: LocalDate): List<String> =
        (state.value.day(date).content as DayContent.Loaded).appointments.map { it.id }

    @Test
    fun anchorTodayAndTenantUiFollowTheSession() {
        val vm = viewModel()
        assertEquals(today, vm.state.value.anchor)
        assertEquals(today, vm.state.value.today)
        assertEquals(kyiv, vm.state.value.zone)

        val studio = TenantUi(TenantMode.Studio, MembershipRole.Owner)
        sessions.state.value = Session("Олена", "Студія", ZoneId.of("Asia/Tokyo"), tenantUi = studio)
        assertEquals("anchor stays fixed", today, vm.state.value.anchor)
        assertEquals(LocalDate.of(2026, 12, 7), vm.state.value.today)
        assertEquals(studio, vm.state.value.tenantUi)
    }

    @Test
    fun cachedDayIsShownAtOnceAndReloadedOnceWhenShown() {
        calendar.seed(TestCalendar.day(today, TestCalendar.appointment("old", today, 10)), at = Instant.parse("2026-12-06T08:00:00Z"))
        calendar.server = mapOf(today to TestCalendar.day(today, TestCalendar.appointment("new", today, 11)))
        val pending = CompletableDeferred<Unit>()
        calendar.pending = pending
        val vm = viewModel()

        vm.onDayShown(today)
        assertEquals("the cache is on screen while loading", listOf("old"), vm.appointmentIds(today))
        assertFalse("background reload shows no indicator", vm.state.value.day(today).isRefreshing)

        pending.complete(Unit)
        assertEquals(listOf("new"), vm.appointmentIds(today))
        vm.onDayShown(today)
        assertEquals(listOf(today..today), calendar.refreshCalls)
    }

    @Test
    fun pullToRefreshShowsTheIndicatorOverCachedContent() {
        calendar.server = mapOf(today to TestCalendar.day(today, TestCalendar.appointment("a1", today, 10)))
        val vm = viewModel()
        vm.onDayShown(today)

        val pending = CompletableDeferred<Unit>()
        calendar.pending = pending
        vm.refresh(today)
        assertTrue(vm.state.value.day(today).isRefreshing)
        vm.refresh(today) // ignored while loading
        pending.complete(Unit)

        assertFalse(vm.state.value.day(today).isRefreshing)
        assertEquals(2, calendar.refreshCalls.size)
    }

    @Test
    fun withoutCacheAFailureIsShownAndRetriedWhenShownAgain() {
        calendar.failure = ApiError.Network(IOException("offline"))
        val vm = viewModel()

        vm.onDayShown(today)
        assertEquals(DayContent.Failed(UserError.Network), vm.state.value.day(today).content)

        calendar.failure = null
        calendar.server = mapOf(today to TestCalendar.day(today))
        vm.onDayShown(today)
        assertEquals(DayContent.Loaded(emptyList()), vm.state.value.day(today).content)
    }

    @Test
    fun offlineTheLastLoadedDayStaysWithItsTime() {
        val loadedAt = Instant.parse("2026-12-06T12:32:00Z")
        calendar.seed(TestCalendar.day(today, TestCalendar.appointment("a1", today, 10)), at = loadedAt)
        calendar.failure = ApiError.Network(IOException("offline"))
        val vm = viewModel()

        vm.onDayShown(today)

        assertEquals(listOf("a1"), vm.appointmentIds(today))
        assertEquals(loadedAt, vm.state.value.day(today).updatedAt)
    }

    @Test
    fun visibleScreenReloadsOnSignalsAndShowsChangesAndDeletions() {
        calendar.server = mapOf(today to TestCalendar.day(today, TestCalendar.appointment("a1", today, 10), TestCalendar.appointment("a2", today, 12)))
        val vm = viewModel()
        vm.onVisible()
        vm.onDayShown(today)
        assertEquals(listOf("a1", "a2"), vm.appointmentIds(today))

        // While offline a2 was cancelled and a3 booked; the network comes back.
        calendar.server = mapOf(today to TestCalendar.day(today, TestCalendar.appointment("a1", today, 10), TestCalendar.appointment("a3", today, 15)))
        refreshes.emit(RefreshSignal(RefreshReason.Reconnected))

        assertEquals(listOf("a1", "a3"), vm.appointmentIds(today))
    }

    @Test
    fun signalsForOtherDatesOrDataAreIgnored() {
        calendar.server = mapOf(today to TestCalendar.day(today))
        val vm = viewModel()
        vm.onVisible()
        vm.onDayShown(today)

        refreshes.emit(RefreshSignal(RefreshReason.Realtime, RefreshScope.Calendar(tomorrow, tomorrow)))
        refreshes.emit(RefreshSignal(RefreshReason.Realtime, RefreshScope.Conversations))
        assertEquals(1, calendar.refreshCalls.size)

        refreshes.emit(RefreshSignal(RefreshReason.Realtime, RefreshScope.Calendar(today, tomorrow)))
        assertEquals(2, calendar.refreshCalls.size)
    }

    @Test
    fun hiddenScreenDoesNotReloadAndReloadsWhenVisibleAgain() {
        calendar.server = mapOf(today to TestCalendar.day(today))
        val vm = viewModel()
        vm.onVisible()
        vm.onDayShown(today)
        vm.onHidden()

        refreshes.emit(RefreshSignal(RefreshReason.Push))
        assertEquals(1, calendar.refreshCalls.size)

        vm.onVisible()
        assertEquals("back on screen: the open day is re-read", 2, calendar.refreshCalls.size)
        refreshes.emit(RefreshSignal(RefreshReason.Foreground))
        assertEquals(3, calendar.refreshCalls.size)
    }

    @Test
    fun failedReloadOverCachedDayIsReportedOnceExceptOffline() = runTest {
        calendar.seed(TestCalendar.day(today))
        val vm = viewModel()

        vm.effects.test {
            calendar.failure = ApiError.Http(500, null)
            vm.onDayShown(today)
            assertEquals(TodayEffect.ShowError(UserError.Server), awaitItem())

            calendar.failure = ApiError.Network(IOException("offline"))
            vm.refresh(today)
            expectNoEvents()
        }
    }
}
