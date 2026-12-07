package ua.nails.feature.rules

import androidx.compose.ui.test.junit4.v2.createComposeRule
import java.time.DayOfWeek
import java.time.LocalDate
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import ua.nails.core.model.DayMinute
import ua.nails.core.model.ExceptionMode
import ua.nails.core.model.IntervalKind
import ua.nails.core.model.ScheduleException
import ua.nails.core.model.ScheduleInterval
import ua.nails.core.model.StaffMember
import ua.nails.core.model.WeeklyTemplate
import ua.nails.core.testing.FakeBookingRulesRepository
import ua.nails.core.testing.assertDrawnInEveryScheme

/**
 * Screenshot tests of «Графік роботи» and «Правила запису» (plan 1.4.4) in every color scheme, light and dark: PNGs for
 * the review of how clear the screens are (`build/outputs/screenshots/schedule-rules*`).
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(qualifiers = "w360dp-h640dp-xhdpi")
class RulesScreenshotTest {
    @get:Rule
    val compose = createComposeRule()

    private val today = LocalDate.of(2026, 12, 7)
    private val template = WeeklyTemplate(
        "t0",
        LocalDate.of(2026, 11, 1),
        null,
        DayOfWeek.entries.take(5).flatMap { day ->
            listOf(
                ScheduleInterval(day, DayMinute.of(9), DayMinute.of(18)),
                ScheduleInterval(day, DayMinute.of(13), DayMinute.of(14), IntervalKind.Break),
            )
        },
    )

    @Test
    fun workSchedule() = compose.assertDrawnInEveryScheme(name = "schedule-rules", accent = { primary }) {
        WorkScheduleScreen(
            WorkScheduleUiState(
                today = today,
                staff = listOf(StaffMember("s1", "Олена")),
                staffId = "s1",
                templates = listOf(template),
                exceptions = listOf(
                    ScheduleException("e1", "s1", today.plusDays(3), today.plusDays(3), ExceptionMode.AddBreak, "Лікар", listOf(ScheduleInterval(null, DayMinute.of(14), DayMinute.of(15), IntervalKind.Break))),
                    ScheduleException("e2", "s1", today.plusDays(17), today.plusDays(19), ExceptionMode.DayOff, null, emptyList()),
                ),
                loaded = true,
            ),
        )
    }

    @Test
    fun bookingRules() = compose.assertDrawnInEveryScheme(name = "booking-rules", accent = { primary }) {
        val rules = FakeBookingRulesRepository.DEFAULT_RULES
        BookingRulesScreen(
            BookingRulesUiState(today = today, isOwner = true, isStudio = false, isLoading = false, base = rules, form = RulesForm.of(rules)),
        )
    }
}
