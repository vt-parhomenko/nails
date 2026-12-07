package ua.nails.feature.widget

import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.data.refresh.RefreshReason
import ua.nails.core.data.refresh.RefreshScope
import ua.nails.core.data.refresh.RefreshSignal
import ua.nails.core.model.Appearance
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.model.Session
import ua.nails.core.network.ApiError
import ua.nails.core.testing.FakeAppearanceRepository
import ua.nails.core.testing.FakeCalendarRepository
import ua.nails.core.testing.FakeCalendarSlotsRepository
import ua.nails.core.testing.FakeRefreshCoordinator
import ua.nails.core.testing.FakeSessionRepository
import ua.nails.core.testing.TestCalendar
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.testing.TestCalendar.appointment

@OptIn(ExperimentalCoroutinesApi::class)
class ScheduleWidgetSyncTest {
    private val now = Instant.parse("2026-12-07T08:00:00Z")
    private val today = LocalDate.of(2026, 12, 7)
    private val week = today..today.plusDays(6)
    private val clock = Clock.fixed(now, KYIV)
    private val signedIn = Session(userName = "Олена", tenantName = "Студія", timeZone = KYIV, key = "k1")

    private val sessions = FakeSessionRepository(signedIn)
    private val calendar = FakeCalendarRepository { now }
    private val slots = FakeCalendarSlotsRepository()
    private val appearance = FakeAppearanceRepository()
    private val refreshes = FakeRefreshCoordinator()
    private val updater = FakeUpdater()
    private val scheduler = FakeScheduler()
    private val data = object : ScheduleWidgetData {
        override val session = sessions.session
        override val appearance = this@ScheduleWidgetSyncTest.appearance.appearance
        override val clock: Clock = this@ScheduleWidgetSyncTest.clock

        override fun cachedDays(from: LocalDate, to: LocalDate) = calendar.observeCached(from, to)

        override fun cachedSlots(from: LocalDate, to: LocalDate) = slots.observeCached(from, to)
    }
    private val refresher = ScheduleWidgetRefresher(sessions, calendar, slots, updater, clock)

    private fun TestScope.started(): ScheduleWidgetSync =
        ScheduleWidgetSync(sessions, data, refreshes, refresher, updater, scheduler, backgroundScope).also {
            it.start()
            // advanceUntilIdle() does not run backgroundScope; runCurrent() and advanceTimeBy() do.
            settle()
        }

    private fun TestScope.settle() {
        advanceTimeBy(ScheduleWidgetSync.REDRAW_DEBOUNCE_MS + 1)
        runCurrent()
    }

    @Test
    fun placedWidgetsAreRedrawnWhenTheAppSyncsTheCalendar() = runTest {
        started()
        val atStart = updater.redraws

        calendar.seed(TestCalendar.day(today, appointment("a1", today, 11)))
        settle()

        assertEquals(atStart + 1, updater.redraws)
    }

    @Test
    fun signOutRedrawsAtOnceAndTheWidgetThenHasNoData() = runTest {
        calendar.seed(TestCalendar.day(today, appointment("a1", today, 11)))
        started()
        val atStart = updater.redraws

        // What sign-out does: the session goes, then the account's cache is wiped.
        sessions.logout()
        calendar.cache.value = emptyMap()
        settle()

        assertEquals("one redraw for the burst", atStart + 1, updater.redraws)
        val inputs = data.inputs().first()
        assertNull(inputs.session)
        assertTrue(inputs.days.isEmpty())
        assertEquals(ScheduleWidgetState.SignedOut, scheduleWidgetState(inputs.session, ScheduleWidgetMode.Today, inputs.days, now))
    }

    @Test
    fun anotherColorSchemeRedraws() = runTest {
        started()
        val atStart = updater.redraws

        appearance.setColorScheme(ColorSchemeName.Green)
        settle()

        assertEquals(atStart + 1, updater.redraws)
        assertEquals(Appearance(colorScheme = ColorSchemeName.Green), data.inputs().first().appearance)
    }

    @Test
    fun calendarEventsReloadTheDaysTheWidgetShows() = runTest {
        started()

        refreshes.emit(RefreshSignal(RefreshReason.Realtime, RefreshScope.Calendar(today.plusDays(1), today.plusDays(1))))
        runCurrent()
        refreshes.emit(RefreshSignal(RefreshReason.Push))
        runCurrent()

        assertEquals(listOf(week, week), calendar.refreshCalls)
    }

    @Test
    fun otherSignalsAndOtherDatesLoadNothing() = runTest {
        started()

        refreshes.emit(RefreshSignal(RefreshReason.Realtime, RefreshScope.Calendar(today.plusDays(10), today.plusDays(12))))
        refreshes.emit(RefreshSignal(RefreshReason.Realtime, RefreshScope.Conversations))
        // The open screen reloads itself on these; the periodic work keeps the widget fresh.
        refreshes.emit(RefreshSignal(RefreshReason.Foreground))
        refreshes.emit(RefreshSignal(RefreshReason.Reconnected))
        runCurrent()

        assertTrue(calendar.refreshCalls.isEmpty())
    }

    @Test
    fun aSignInLoadsTheWidgetDays() = runTest {
        sessions.state.value = null
        started()
        assertTrue("the session the process started with is not a sign-in", calendar.refreshCalls.isEmpty())

        sessions.state.value = signedIn.copy(key = "k2")
        runCurrent()

        assertEquals(listOf(week), calendar.refreshCalls)
    }

    @Test
    fun withoutPlacedWidgetsNothingRuns() = runTest {
        updater.placed = false
        started()

        calendar.seed(TestCalendar.day(today))
        refreshes.emit(RefreshSignal(RefreshReason.Push))
        sessions.logout()
        settle()

        assertEquals(0, updater.redraws)
        assertTrue(calendar.refreshCalls.isEmpty())
        assertEquals(0, scheduler.keepRefreshingCalls)
    }

    @Test
    fun thePeriodicRefreshIsScheduledWhilstWidgetsExist() = runTest {
        started()

        assertEquals(1, scheduler.keepRefreshingCalls)
    }

    @Test
    fun theWorkerReloadsAndRedrawsEvenWhenTheServerFails() = runTest {
        calendar.failure = ApiError.Network(java.io.IOException("offline"))

        refresher.refreshAndRedraw()

        assertEquals(listOf(week), calendar.refreshCalls)
        assertEquals(1, updater.redraws)
    }

    @Test
    fun signedOutTheWorkerLoadsNothingButStillRedraws() = runTest {
        sessions.state.value = null

        assertNull(refresher.refresh())
        refresher.refreshAndRedraw()

        assertTrue(calendar.refreshCalls.isEmpty())
        assertEquals(1, updater.redraws)
    }

    @Test
    fun theWorkerAlsoKeepsTheFreeSlotsOfTheWidgetDays() = runTest {
        slots.server = mapOf(today to keptSlots(today, version = 0))

        refresher.refresh()

        assertEquals("one GET /calendar/slots for the same seven days", listOf(today to null), slots.calls)
        assertEquals(setOf(today), slots.cached.value.keys)
    }

    @Test
    fun slotsOlderThanTheCachedDaysAreReloadedOncePerChange() = runTest {
        calendar.seed(TestCalendar.day(today).copy(calendarVersion = 5))
        slots.cached.value = mapOf(today to keptSlots(today, version = 4))
        started()
        reconcile()

        assertEquals("the slots only", listOf(today to null), slots.calls)
        assertTrue(calendar.refreshCalls.isEmpty())

        // The reload failed (offline): the same pair is not retried until something changes.
        reconcile()
        assertEquals(1, slots.calls.size)
    }

    @Test
    fun slotsNewerThanTheCachedDaysReloadTheDaysToo() = runTest {
        calendar.seed(TestCalendar.day(today).copy(calendarVersion = 5))
        slots.cached.value = mapOf(today to keptSlots(today, version = 6))
        started()
        reconcile()

        assertEquals(listOf(week), calendar.refreshCalls)
    }

    @Test
    fun matchingSlotsLoadNothing() = runTest {
        calendar.seed(TestCalendar.day(today).copy(calendarVersion = 5), TestCalendar.day(today.plusDays(1)).copy(calendarVersion = 5))
        slots.cached.value = mapOf(today to keptSlots(today, version = 5), today.plusDays(1) to keptSlots(today.plusDays(1), version = 5))
        started()
        reconcile()

        assertTrue(slots.calls.isEmpty())
        assertTrue(calendar.refreshCalls.isEmpty())
    }

    private fun TestScope.reconcile() {
        advanceTimeBy(ScheduleWidgetSync.SLOTS_RECONCILE_DEBOUNCE_MS + 1)
        runCurrent()
    }

    private fun keptSlots(date: LocalDate, version: Long) = CalendarSlots(
        from = date,
        to = date,
        timeZone = KYIV,
        calendarVersion = version,
        asOf = OffsetDateTime.parse("2026-12-07T09:55:00+02:00"),
        serviceId = null,
        addonIds = emptyList(),
        staff = emptyList(),
    )

    private class FakeUpdater : ScheduleWidgetUpdater {
        var placed = true
        var redraws = 0

        override suspend fun hasWidgets() = placed

        override suspend fun updateAll() {
            redraws++
        }
    }

    private class FakeScheduler : ScheduleWidgetScheduler {
        var keepRefreshingCalls = 0

        override fun keepRefreshing() {
            keepRefreshingCalls++
        }

        override fun refreshNow() = Unit

        override fun stop() = Unit
    }
}
