package ua.nails.feature.rules

import java.io.IOException
import java.time.Clock
import java.time.DayOfWeek
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneOffset
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.JsonObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.data.refresh.RefreshScope
import ua.nails.core.data.refresh.RefreshSignal
import ua.nails.core.data.refresh.RefreshReason
import ua.nails.core.model.DayMinute
import ua.nails.core.model.ExceptionMode
import ua.nails.core.model.IntervalKind
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.ScheduleException
import ua.nails.core.model.ScheduleInterval
import ua.nails.core.model.Session
import ua.nails.core.model.StaffMember
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.model.WeeklyTemplate
import ua.nails.core.network.ApiError
import ua.nails.core.network.Problem
import ua.nails.core.network.ProblemCode
import ua.nails.core.testing.FakeRefreshCoordinator
import ua.nails.core.testing.FakeScheduleRepository
import ua.nails.core.testing.FakeSessionRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.ui.error.UserError

class ScheduleViewModelsTest {
    @get:Rule
    val main = MainDispatcherRule()

    /** Monday 2026-12-07, 12:00 in Kyiv. */
    private val clock = Clock.fixed(Instant.parse("2026-12-07T10:00:00Z"), ZoneOffset.UTC)
    private val today = LocalDate.of(2026, 12, 7)
    private val solo = TenantUi(TenantMode.Solo, MembershipRole.Owner, ownStaffId = "s1", staff = listOf(StaffMember("s1", "Олена")))
    private val sessions = FakeSessionRepository(Session("Олена", "Студія", KYIV, tenantUi = solo))
    private val schedule = FakeScheduleRepository()
    private val refreshes = FakeRefreshCoordinator()

    private fun interval(day: DayOfWeek?, from: Int, to: Int, kind: IntervalKind = IntervalKind.Work) =
        ScheduleInterval(day, DayMinute.of(from), DayMinute.of(to), kind)

    private val weekdays = listOf(DayOfWeek.MONDAY, DayOfWeek.TUESDAY, DayOfWeek.WEDNESDAY, DayOfWeek.THURSDAY, DayOfWeek.FRIDAY)
    private val current = WeeklyTemplate("t0", LocalDate.of(2026, 11, 1), null, weekdays.map { interval(it, 9, 18) } + interval(DayOfWeek.MONDAY, 13, 14, IntervalKind.Break))

    private fun error422(vararg fields: Pair<String, String>) = ApiError.Http(
        422,
        Problem(422, ProblemCode.VALIDATION_FAILED, "Перевірте", null, fields.associate { (k, v) -> k to listOf(v) }, JsonObject(emptyMap())),
    )

    // «Графік роботи».

    @Test
    fun scheduleShowsTheVersionInForceLaterOnesAndExceptionsFromToday() {
        val later = WeeklyTemplate("t1", LocalDate.of(2027, 1, 1), null, listOf(interval(DayOfWeek.MONDAY, 10, 16)))
        schedule.templates["s1"] = listOf(current.copy(validTo = LocalDate.of(2026, 12, 31)), later)
        schedule.exceptions["s1"] = listOf(
            ScheduleException("e2", "s1", today.plusDays(9), today.plusDays(9), ExceptionMode.DayOff, null, emptyList()),
            ScheduleException("e1", "s1", today.plusDays(2), today.plusDays(4), ExceptionMode.AddBreak, "Лікар", listOf(interval(null, 14, 15, IntervalKind.Break))),
        )
        val vm = WorkScheduleViewModel(sessions, schedule, refreshes, clock)

        vm.onVisible()

        val state = vm.state.value
        assertEquals("s1", state.staffId)
        assertTrue("a solo master picks no one", state.staff.isEmpty())
        assertEquals("t0", state.current?.id)
        assertEquals(listOf("t1"), state.later.map { it.id })
        assertEquals("by date", listOf("e1", "e2"), state.exceptions.map { it.id })
        assertTrue(schedule.calls.any { it == "exceptions s1 $today ${today.plusDays(365)}" })
    }

    @Test
    fun studioOwnerPicksAMasterAndSeesTheirSchedule() {
        val owner = TenantUi(TenantMode.Studio, MembershipRole.Owner, ownStaffId = null, staff = listOf(StaffMember("s1", "Олена"), StaffMember("s2", "Ірина")))
        sessions.state.value = Session("Власниця", "Студія", KYIV, tenantUi = owner)
        schedule.templates["s1"] = listOf(current)
        schedule.templates["s2"] = listOf(current.copy(id = "t2"))
        val vm = WorkScheduleViewModel(sessions, schedule, refreshes, clock)
        vm.onVisible()
        assertEquals("the owner who does not work starts with the first master", "s1", vm.state.value.staffId)
        assertEquals(2, vm.state.value.staff.size)

        vm.selectStaff("s2")

        assertEquals("s2", vm.state.value.staffId)
        assertEquals("t2", vm.state.value.current?.id)
    }

    @Test
    fun scheduleFailureOffersARetryAndCalendarSignalsReloadIt() {
        schedule.loadFailure = ApiError.Network(IOException("offline"))
        val vm = WorkScheduleViewModel(sessions, schedule, refreshes, clock)
        vm.onVisible()
        assertEquals(UserError.Network, vm.state.value.loadError)

        schedule.loadFailure = null
        schedule.templates["s1"] = listOf(current)
        refreshes.emit(RefreshSignal(RefreshReason.Foreground, RefreshScope.Everything))

        assertNull(vm.state.value.loadError)
        assertEquals("t0", vm.state.value.current?.id)
    }

    // Weekly template.

    @Test
    fun templateStartsFromTheVersionInForceAndSavesFromToday() = runTest(main.dispatcher) {
        schedule.templates["s1"] = listOf(current)
        val vm = WeeklyTemplateViewModel(WeeklyTemplateKey("s1"), sessions, schedule, clock)
        val state = vm.state.value
        assertEquals(today, state.validFrom)
        assertEquals(listOf(DayMinute.of(9) to DayMinute.of(18)), state.rows(DayOfWeek.MONDAY).filter { it.kind == IntervalKind.Work }.map { it.start to it.end })
        assertTrue(state.isWorking(DayOfWeek.FRIDAY))
        assertFalse(state.isWorking(DayOfWeek.SATURDAY))
        assertFalse("nothing changed yet", state.canSave)

        // Saturday on copies Friday; a second interval on Monday after the break.
        vm.setWorking(DayOfWeek.SATURDAY, true)
        vm.addRow(DayOfWeek.MONDAY, IntervalKind.Work)
        val added = vm.state.value.rows(DayOfWeek.MONDAY).last { it.kind == IntervalKind.Work }
        vm.setStart(DayOfWeek.MONDAY, added.key, DayMinute.of(19))
        vm.setEnd(DayOfWeek.MONDAY, added.key, DayMinute.END_OF_DAY)
        vm.setWorking(DayOfWeek.FRIDAY, false)
        assertEquals(listOf(DayMinute.of(9) to DayMinute.of(18)), vm.state.value.rows(DayOfWeek.SATURDAY).map { it.start to it.end })
        vm.save()

        val (staff, validFrom, intervals) = schedule.templatePuts.single()
        assertEquals("s1", staff)
        assertNull("today is the server's default", validFrom)
        assertTrue(interval(DayOfWeek.SATURDAY, 9, 18) in intervals)
        assertTrue(ScheduleInterval(DayOfWeek.MONDAY, DayMinute.of(19), DayMinute.END_OF_DAY) in intervals)
        assertTrue("Friday is off", intervals.none { it.weekday == DayOfWeek.FRIDAY })
        assertEquals("work first, breaks after, by weekday", DayOfWeek.MONDAY, intervals.first().weekday)
        assertEquals(WeeklyTemplateEffect.Saved, vm.effects.first())
    }

    @Test
    fun serverErrorsOfRowsLandOnTheRowsThatWereSent() {
        schedule.templates["s1"] = listOf(current)
        val vm = WeeklyTemplateViewModel(WeeklyTemplateKey("s1"), sessions, schedule, clock)
        vm.addRow(DayOfWeek.TUESDAY, IntervalKind.Break)
        vm.setValidFrom(today.plusDays(3))
        // Sent order: Monday work, Monday break, Tuesday work, Tuesday break…
        val tuesdayBreak = vm.state.value.rows(DayOfWeek.TUESDAY).single { it.kind == IntervalKind.Break }
        schedule.failOn["template"] = error422("intervals.3" to "Перерва має бути в межах робочого часу цього дня.", "valid_from" to "Дата вже минула")

        vm.save()

        val state = vm.state.value
        assertEquals(mapOf(tuesdayBreak.key to "Перерва має бути в межах робочого часу цього дня."), state.rowErrors)
        assertEquals(listOf("Дата вже минула"), state.formErrors)
        assertFalse(state.isSaving)
    }

    @Test
    fun anEndNotAfterTheStartBlocksSavingAndLaterVersionsAreNamed() {
        val later = WeeklyTemplate("t1", LocalDate.of(2027, 1, 1), null, listOf(interval(DayOfWeek.MONDAY, 10, 16)))
        schedule.templates["s1"] = listOf(current.copy(validTo = LocalDate.of(2026, 12, 31)), later)
        val vm = WeeklyTemplateViewModel(WeeklyTemplateKey("s1"), sessions, schedule, clock)
        assertEquals("editing from today replaces the later version", listOf("t1"), vm.state.value.replacedLater.map { it.id })
        val row = vm.state.value.rows(DayOfWeek.MONDAY).first()

        vm.setEnd(DayOfWeek.MONDAY, row.key, DayMinute.of(8))

        assertTrue(vm.state.value.hasInvalidRows)
        assertFalse(vm.state.value.canSave)

        // Editing the later version keeps its own start date.
        val laterVm = WeeklyTemplateViewModel(WeeklyTemplateKey("s1", "t1"), sessions, schedule, clock)
        assertEquals(LocalDate.of(2027, 1, 1), laterVm.state.value.validFrom)
        assertTrue(laterVm.state.value.replacedLater.isEmpty())
    }

    // Exceptions.

    @Test
    fun newExceptionWithOtherHoursIsSentForEveryDayOfThePeriod() = runTest(main.dispatcher) {
        val vm = ScheduleExceptionViewModel(ScheduleExceptionKey("s1"), sessions, schedule, clock)
        assertEquals(today, vm.state.value.dateFrom)
        assertEquals(ExceptionMode.DayOff, vm.state.value.mode)
        assertTrue("a day off today is a valid exception", vm.state.value.canSave)

        vm.setDateFrom(today.plusDays(5))
        assertEquals("the end follows the start", today.plusDays(5), vm.state.value.dateTo)
        vm.setDateTo(today.plusDays(6))
        vm.setMode(ExceptionMode.Replace)
        assertEquals("a default row", 1, vm.state.value.visibleRows.size)
        vm.addRow(IntervalKind.Break)
        vm.setNote("  Навчання ")
        vm.save()

        val draft = schedule.exceptionWrites.single().second
        assertEquals(today.plusDays(5), draft.dateFrom)
        assertEquals(today.plusDays(6), draft.dateTo)
        assertEquals(ExceptionMode.Replace, draft.mode)
        assertEquals("Навчання", draft.note)
        assertEquals(listOf(interval(null, 9, 18), interval(null, 13, 14, IntervalKind.Break)), draft.intervals)
        assertEquals(ScheduleExceptionEffect.Done, vm.effects.first())
    }

    @Test
    fun busyTimeKeepsOnlyBreaksAndExtraTimeNeedsARow() {
        val vm = ScheduleExceptionViewModel(ScheduleExceptionKey("s1"), sessions, schedule, clock)
        vm.setMode(ExceptionMode.Replace)
        vm.addRow(IntervalKind.Break)

        vm.setMode(ExceptionMode.AddBreak)
        assertEquals(listOf(IntervalKind.Break), vm.state.value.visibleRows.map { it.kind })

        vm.setMode(ExceptionMode.AddWork)
        assertEquals(listOf(IntervalKind.Work), vm.state.value.visibleRows.map { it.kind })
        vm.removeRow(vm.state.value.visibleRows.single().key)
        assertFalse("extra time without hours", vm.state.value.canSave)
    }

    @Test
    fun editedExceptionGoesWithItsVersionAndAStaleOneIsReRead() = runTest(main.dispatcher) {
        val existing = ScheduleException("e1", "s1", today.plusDays(2), today.plusDays(2), ExceptionMode.AddBreak, "Лікар", listOf(interval(null, 14, 15, IntervalKind.Break)), version = 3)
        schedule.exceptions["s1"] = listOf(existing)
        val vm = ScheduleExceptionViewModel(ScheduleExceptionKey("s1", "e1"), sessions, schedule, clock)
        assertEquals("Лікар", vm.state.value.note)
        assertFalse("unchanged", vm.state.value.canSave)

        // Someone changed it meanwhile.
        schedule.exceptions["s1"] = listOf(existing.copy(version = 4))
        schedule.failOn["update-exception"] = ApiError.Http(412, Problem(412, ProblemCode.VERSION_MISMATCH, null, null))
        vm.setNote("Стоматолог")
        vm.save()
        assertEquals(ScheduleExceptionEffect.ShowError(UserError.Stale), vm.effects.first())
        assertEquals("the new version is taken", 4L, vm.state.value.base?.version)
        assertEquals("the edit stays", "Стоматолог", vm.state.value.note)

        vm.save()
        assertEquals(ScheduleExceptionEffect.Done, vm.effects.first())
        assertEquals("Стоматолог", schedule.exceptions["s1"]!!.single().note)
    }

    @Test
    fun exceptionFieldErrorsAndDeletion() = runTest(main.dispatcher) {
        val existing = ScheduleException("e1", "s1", today, today, ExceptionMode.DayOff, null, emptyList(), version = 1)
        schedule.exceptions["s1"] = listOf(existing)
        val vm = ScheduleExceptionViewModel(ScheduleExceptionKey("s1", "e1"), sessions, schedule, clock)
        vm.setDateTo(today.plusDays(1))
        schedule.failOn["update-exception"] = error422("date_to" to "Не далі ніж за рік")
        vm.save()
        assertEquals("Не далі ніж за рік", vm.state.value.fieldErrors[ExceptionField.DateTo])

        vm.delete()

        assertEquals(ScheduleExceptionEffect.Done, vm.effects.first())
        assertTrue(schedule.exceptions["s1"]!!.isEmpty())
    }

    @Test
    fun missingExceptionSaysItIsGone() {
        val vm = ScheduleExceptionViewModel(ScheduleExceptionKey("s1", "gone"), sessions, schedule, clock)
        assertEquals(UserError.NotFound, vm.state.value.loadError)
    }

    @Test
    fun intervalErrorsAreSplitByTheSentOrder() {
        val split = intervalErrors(
            mapOf("intervals.1.end" to listOf("Кінець"), "intervals.0" to listOf("Перетин"), "intervals" to listOf("Щонайменше один"), "note" to listOf("x")),
            sentKeys = listOf(7, 9),
        )
        assertEquals(mapOf(7 to "Перетин", 9 to "Кінець"), split.byRow)
        assertEquals(listOf("Щонайменше один"), split.other)
    }
}
