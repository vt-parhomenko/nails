package ua.nails.feature.rules

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import java.time.DayOfWeek
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.BookingRulesPeriod
import ua.nails.core.model.ConfirmationMode
import ua.nails.core.model.DayMinute
import ua.nails.core.model.ExceptionMode
import ua.nails.core.model.IntervalKind
import ua.nails.core.model.RuleOverrides
import ua.nails.core.model.ScheduleException
import ua.nails.core.model.ScheduleInterval
import ua.nails.core.model.StaffMember
import ua.nails.core.model.WeeklyTemplate
import ua.nails.core.testing.FakeBookingRulesRepository
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.NetworkStatus
import ua.nails.core.ui.network.TAG_OFFLINE_BANNER

/**
 * The real schedule and rules screens (plan 1.4.4, architecture 10.7, 10.8): offline every change is disabled; the
 * rules are read-only for a studio master. Robolectric SDK 36.
 */
@RunWith(RobolectricTestRunner::class)
class RulesUiTest {
    @get:Rule
    val compose = createComposeRule()

    private val today = LocalDate.of(2026, 12, 7)
    private val rules = FakeBookingRulesRepository.DEFAULT_RULES
    private val template = WeeklyTemplate(
        "t0",
        LocalDate.of(2026, 11, 1),
        null,
        listOf(
            ScheduleInterval(DayOfWeek.MONDAY, DayMinute.of(9), DayMinute.of(13)),
            ScheduleInterval(DayOfWeek.MONDAY, DayMinute.of(15), DayMinute.of(19)),
            ScheduleInterval(DayOfWeek.MONDAY, DayMinute.of(16), DayMinute.of(16, 30), IntervalKind.Break),
            ScheduleInterval(DayOfWeek.TUESDAY, DayMinute.of(10), DayMinute.END_OF_DAY),
        ),
    )

    @Test
    fun scheduleShowsIntervalsBreaksAndExceptionsAndIsReadOnlyOffline() {
        var online by mutableStateOf(false)
        var opened: String? = null
        val state = WorkScheduleUiState(
            today = today,
            staff = listOf(StaffMember("s1", "Олена"), StaffMember("s2", "Ірина")),
            staffId = "s1",
            templates = listOf(template),
            exceptions = listOf(
                ScheduleException("e1", "s1", today.plusDays(3), today.plusDays(3), ExceptionMode.AddBreak, "Лікар", listOf(ScheduleInterval(null, DayMinute.of(14), DayMinute.of(15), IntervalKind.Break))),
            ),
            loaded = true,
        )
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online)) {
                    WorkScheduleScreen(state, onOpenException = { _, id -> opened = id })
                }
            }
        }

        compose.onNodeWithTag(TAG_OFFLINE_BANNER).assertExists()
        compose.onNodeWithTag(TAG_STAFF_CHIPS).assertExists()
        compose.onNodeWithText("09:00–13:00, 15:00–19:00 · перерва 16:00–16:30").assertExists()
        compose.onNodeWithText("10:00–24:00").assertExists()
        compose.onNodeWithTag(TAG_TEMPLATE_EDIT).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_SCHEDULE_LIST).performScrollToNode(hasTestTag(TAG_EXCEPTION_PREFIX + "e1"))
        compose.onNodeWithText("Перерва або зайнятість").assertExists()
        compose.onNodeWithText("перерва 14:00–15:00 · Лікар").assertExists()
        compose.onNodeWithTag(TAG_EXCEPTION_ADD).assertIsNotEnabled()

        online = true
        compose.onNodeWithTag(TAG_OFFLINE_BANNER).assertDoesNotExist()
        compose.onNodeWithTag(TAG_EXCEPTION_ADD).assertIsEnabled()
        compose.onNodeWithTag(TAG_EXCEPTION_PREFIX + "e1").performClick()
        assertEquals("e1", opened)
    }

    @Test
    fun templateEditorTurnsDaysOnAndSavesOnlyOnline() {
        var online by mutableStateOf(false)
        val turned = mutableListOf<Pair<DayOfWeek, Boolean>>()
        var row = 1
        val days = DayOfWeek.entries.associateWith { day ->
            template.intervalsOf(day).map { IntervalRow(row++, it.start, it.end, it.kind) }
        }
        val state = WeeklyTemplateUiState(
            today = today,
            isLoading = false,
            versions = listOf(template),
            base = template,
            validFrom = today,
            days = days + (DayOfWeek.WEDNESDAY to listOf(IntervalRow(99, DayMinute.of(10), DayMinute.of(18)))),
            rowErrors = mapOf(1 to "Інтервал перетинається з іншим інтервалом того самого дня."),
        )
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online)) {
                    WeeklyTemplateScreen(state, actions = TemplateActions(onWorking = { day, on -> turned += day to on }))
                }
            }
        }

        compose.onNodeWithTag(TAG_TEMPLATE_SAVE).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_ROW_ERROR_PREFIX + 1).assertExists()
        compose.onNodeWithText("Понеділок").assertExists()
        compose.onNodeWithTag(TAG_TEMPLATE_FORM).performScrollToNode(hasTestTag(TAG_DAY_SWITCH_PREFIX + DayOfWeek.SATURDAY.name))
        compose.onNodeWithTag(TAG_DAY_SWITCH_PREFIX + DayOfWeek.SATURDAY.name).performClick()
        assertEquals(listOf(DayOfWeek.SATURDAY to true), turned)

        online = true
        compose.onNodeWithTag(TAG_TEMPLATE_SAVE).assertIsEnabled()
    }

    @Test
    fun exceptionEditorShowsTheHoursOfItsModeAndDeletesOnlyOnline() {
        var online by mutableStateOf(false)
        val existing = ScheduleException("e1", "s1", today, today, ExceptionMode.AddBreak, null, emptyList(), version = 1)
        val state = ScheduleExceptionUiState(
            isNew = false,
            today = today,
            isLoading = false,
            base = existing,
            dateFrom = today,
            dateTo = today,
            mode = ExceptionMode.AddBreak,
            rows = listOf(IntervalRow(1, DayMinute.of(14), DayMinute.of(15), IntervalKind.Break)),
            note = "Лікар",
        )
        val modes = mutableListOf<ExceptionMode>()
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online)) {
                    ScheduleExceptionScreen(state, actions = ExceptionActions(onMode = { modes += it }))
                }
            }
        }

        compose.onNodeWithTag(TAG_EXCEPTION_DELETE).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_ROW_PREFIX + 1).assertExists()
        compose.onNodeWithTag(TAG_EXCEPTION_ADD_BREAK).assertExists()
        compose.onNodeWithText("Час роботи").assertDoesNotExist()
        compose.onNodeWithTag(TAG_MODE_PREFIX + ExceptionMode.DayOff.name).performClick()
        assertEquals(listOf(ExceptionMode.DayOff), modes)

        online = true
        compose.onNodeWithTag(TAG_EXCEPTION_DELETE).assertIsEnabled()
    }

    @Test
    fun rulesAreReadOnlyForAStudioMasterAndSaveOnlyOnlineForTheOwner() {
        var online by mutableStateOf(false)
        var owner by mutableStateOf(false)
        val period = BookingRulesPeriod("p1", today.plusDays(10), null, RuleOverrides(confirmationMode = ConfirmationMode.Manual, slotStepMinutes = 30))
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online)) {
                    val form = RulesForm.of(rules)
                    BookingRulesScreen(
                        BookingRulesUiState(
                            today = today,
                            isOwner = owner,
                            isStudio = true,
                            isLoading = false,
                            base = rules,
                            form = form.copy(minLead = "30"),
                            periods = listOf(period),
                        ),
                    )
                }
            }
        }

        compose.onNodeWithTag(TAG_RULES_OWNER_ONLY).assertExists()
        compose.onNodeWithTag(TAG_RULES_SAVE).assertDoesNotExist()
        compose.onNodeWithTag(TAG_RULES_MIN_LEAD).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_RULES_FORM).performScrollToNode(hasTestTag(TAG_RULES_PERIOD_PREFIX + "p1"))
        compose.onNodeWithText("підтвердження вручну · крок 30 хв").assertExists()
        compose.onNodeWithTag(TAG_RULES_PERIOD_ADD).assertDoesNotExist()

        owner = true
        compose.onNodeWithTag(TAG_RULES_OWNER_ONLY).assertDoesNotExist()
        compose.onNodeWithTag(TAG_RULES_SAVE).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_RULES_PERIOD_ADD).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_RULES_ANY_STAFF).assertExists()

        online = true
        compose.onNodeWithTag(TAG_RULES_SAVE).assertIsEnabled()
        compose.onNodeWithTag(TAG_RULES_PERIOD_ADD).assertIsEnabled()
    }

    @Test
    fun periodEditorShowsTheGeneralValueOfEveryRuleItKeeps() {
        val state = BookingRulesPeriodUiState(
            isNew = true,
            today = today,
            isLoading = false,
            general = rules,
            dateFrom = today,
            dateTo = today.plusDays(13),
            form = OverridesForm(minLead = "1440"),
        )
        compose.setContent { NailsTheme { BookingRulesPeriodScreen(state) } }

        compose.onNodeWithText("Загальне: Автоматично").assertExists()
        compose.onNodeWithTag(TAG_PERIOD_MIN_LEAD).assertExists()
        compose.onNodeWithText("= 24 год").assertExists()
        compose.onNodeWithTag(TAG_PERIOD_SAVE).assertIsEnabled()
        compose.onNodeWithTag(TAG_PERIOD_NEED_RULE).assertDoesNotExist()
    }
}
