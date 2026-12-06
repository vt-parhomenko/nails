package ua.nails.feature.rules

import java.time.Clock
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
import ua.nails.core.model.BookingRulesPeriod
import ua.nails.core.model.ConfirmationMode
import ua.nails.core.model.DayMinute
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.RuleOverrides
import ua.nails.core.model.Session
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.network.ApiError
import ua.nails.core.network.Problem
import ua.nails.core.network.ProblemCode
import ua.nails.core.testing.FakeBookingRulesRepository
import ua.nails.core.testing.FakeSessionRepository
import ua.nails.core.testing.MainDispatcherRule
import ua.nails.core.testing.TestCalendar.KYIV

class BookingRulesViewModelsTest {
    @get:Rule
    val main = MainDispatcherRule()

    private val clock = Clock.fixed(Instant.parse("2026-12-07T10:00:00Z"), ZoneOffset.UTC)
    private val today = LocalDate.of(2026, 12, 7)
    private val sessions = FakeSessionRepository(Session("Олена", "Студія", KYIV, tenantUi = TenantUi(TenantMode.Solo, MembershipRole.Owner)))
    private val repository = FakeBookingRulesRepository()

    private fun error422(vararg fields: Pair<String, String>) = ApiError.Http(
        422,
        Problem(422, ProblemCode.VALIDATION_FAILED, "Перевірте", null, fields.associate { (k, v) -> k to listOf(v) }, JsonObject(emptyMap())),
    )

    @Test
    fun rulesAreEditedAndSentWhole() = runTest(main.dispatcher) {
        val vm = BookingRulesViewModel(sessions, repository, clock)
        vm.onVisible()
        assertTrue(vm.state.value.isOwner)
        assertFalse("nothing changed", vm.state.value.canSave)

        vm.edit { it.copy(confirmation = ConfirmationMode.Manual, stepBackToBack = false, step = "30", compaction = true, compactionSlots = "4", minLead = "180") }
        vm.edit { it.copy(reminderTime = DayMinute.of(19, 30), bufferAfter = "10") }
        assertTrue(vm.state.value.canSave)
        vm.save()

        val sent = repository.ruleWrites.single()
        assertEquals(ConfirmationMode.Manual, sent.confirmationMode)
        assertEquals(30, sent.slotStepMinutes)
        assertTrue(sent.compactionEnabled)
        assertEquals(4, sent.compactionSlots)
        assertEquals(180, sent.minLeadMinutes)
        assertEquals(10, sent.bufferAfterMin)
        assertEquals(DayMinute.of(19, 30), sent.reminderTime)
        assertEquals(BookingRulesEffect.Saved, vm.effects.first())
        assertFalse("saved — nothing to send", vm.state.value.canSave)

        // Back to back again: the step is sent as null.
        vm.edit { it.copy(stepBackToBack = true) }
        vm.save()
        assertNull(repository.ruleWrites.last().slotStepMinutes)
    }

    @Test
    fun aNumberOutOfRangeBlocksSavingAndServerErrorsLandOnFields() {
        val vm = BookingRulesViewModel(sessions, repository, clock)
        vm.onVisible()

        vm.edit { it.copy(horizon = "400") }
        assertEquals(setOf(RuleField.Horizon), vm.state.value.form?.invalid)
        assertFalse(vm.state.value.canSave)

        vm.edit { it.copy(horizon = "90", minLead = "30") }
        repository.failOn["update"] = error422("min_lead_minutes" to "Не більше 43200", "unknown" to "Інше")
        vm.save()
        assertEquals("Не більше 43200", vm.state.value.serverErrors[RuleField.MinLead])
    }

    @Test
    fun aStudioMasterSeesTheRulesButCannotSave() {
        sessions.state.value = Session("Ірина", "Студія", KYIV, tenantUi = TenantUi(TenantMode.Studio, MembershipRole.Master))
        val vm = BookingRulesViewModel(sessions, repository, clock)
        vm.onVisible()

        vm.edit { it.copy(minLead = "30") }

        assertFalse(vm.state.value.isOwner)
        assertFalse(vm.state.value.canSave)
    }

    @Test
    fun returningToTheScreenKeepsUnsavedEditsButShowsNewPeriods() {
        val vm = BookingRulesViewModel(sessions, repository, clock)
        vm.onVisible()
        vm.edit { it.copy(minLead = "30") }
        repository.periods = listOf(BookingRulesPeriod("p1", today, null, RuleOverrides(confirmationMode = ConfirmationMode.Manual)))

        vm.onVisible()

        assertEquals("30", vm.state.value.form?.minLead)
        assertEquals(listOf("p1"), vm.state.value.periods.map { it.id })
    }

    @Test
    fun newPeriodSendsOnlyTheRulesThatDiffer() = runTest(main.dispatcher) {
        val vm = BookingRulesPeriodViewModel(BookingRulesPeriodKey(), sessions, repository, clock)
        val state = vm.state.value
        assertEquals(today, state.dateFrom)
        assertEquals(today.plusDays(13), state.dateTo)
        assertFalse("no rule yet", state.hasRule)
        assertFalse(state.canSave)

        vm.edit { it.copy(confirmation = ConfirmationMode.Manual, minLead = "1440") }
        vm.setDateTo(null)
        vm.save()

        val sent = repository.periodWrites.single()
        assertNull("open-ended", sent.dateTo)
        assertEquals(RuleOverrides(minLeadMinutes = 1440, confirmationMode = ConfirmationMode.Manual), sent.rules)
        assertEquals(BookingRulesPeriodEffect.Done, vm.effects.first())
    }

    @Test
    fun periodEditKeepsItsRulesAndShowsAnOverlap() = runTest(main.dispatcher) {
        repository.periods = listOf(BookingRulesPeriod("p1", today.plusDays(3), today.plusDays(10), RuleOverrides(compactionEnabled = true, compactionSlots = 2), version = 5))
        val vm = BookingRulesPeriodViewModel(BookingRulesPeriodKey("p1"), sessions, repository, clock)
        assertEquals(true, vm.state.value.form.compaction)
        assertEquals("2", vm.state.value.form.compactionSlots)
        assertFalse("unchanged", vm.state.value.canSave)

        vm.setDateFrom(today.plusDays(1))
        repository.failOn["update-period"] = error422("date_from" to "Період перетинається з іншим")
        vm.save()
        assertEquals("Період перетинається з іншим", vm.state.value.serverErrors[RuleField.DateFrom])

        vm.edit { it.copy(compaction = null, compactionSlots = null, horizon = "30") }
        vm.save()
        assertEquals(RuleOverrides(horizonDays = 30), repository.periods.single().rules)
        assertEquals(today.plusDays(1), repository.periods.single().dateFrom)

        val deleting = BookingRulesPeriodViewModel(BookingRulesPeriodKey("p1"), sessions, repository, clock)
        deleting.delete()
        assertEquals(BookingRulesPeriodEffect.Done, deleting.effects.first())
        assertTrue(repository.periods.isEmpty())
    }

    @Test
    fun overridesFormKeepsCompactionAsOneChoice() {
        val form = OverridesForm(compaction = false, compactionSlots = "3")
        assertEquals("slots go only with compaction on", RuleOverrides(compactionEnabled = false), form.toOverrides())
        assertEquals(setOf(RuleField.CompactionSlots), OverridesForm(compaction = true, compactionSlots = "0").invalid)
        assertNull(OverridesForm(step = "3").toOverrides())
    }
}
