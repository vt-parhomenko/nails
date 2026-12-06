package ua.nails.feature.schedule

import androidx.compose.ui.test.junit4.v2.createComposeRule
import java.time.Instant
import java.time.LocalDate
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentItem
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Cached
import ua.nails.core.model.Money
import ua.nails.core.model.ServiceKind
import ua.nails.core.testing.TestCalendar
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.testing.assertDrawnInEveryScheme

/**
 * Screenshot tests of plan 1.4.12: «Сьогодні» (past, current, pending and upcoming appointments), «Тиждень» and the
 * appointment details in every color scheme, light and dark.
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(qualifiers = "w360dp-h640dp-xhdpi")
class ScheduleScreenshotTest {
    @get:Rule
    val compose = createComposeRule()

    private val today = LocalDate.of(2026, 12, 7)
    private val loadedAt = Instant.parse("2026-12-07T09:05:00Z")

    // 11:30 in Kyiv: one appointment is over, one is in progress, the rest are ahead.
    private val now = Instant.parse("2026-12-07T09:30:00Z")

    private val day = TestCalendar.day(
        today,
        TestCalendar.appointment("a1", today, 9, client = "Олена", services = listOf("Манікюр", "Покриття")),
        TestCalendar.appointment("a2", today, 11, client = "Ірина"),
        TestCalendar.appointment("a3", today, 15, client = "Надія", status = AppointmentStatus.Pending),
        TestCalendar.appointment("a4", today, 16, client = "Марія", services = listOf("Педикюр")),
    )

    @Test
    fun today() = compose.assertDrawnInEveryScheme(name = "today", accent = { primaryContainer }) {
        TodayScreen(
            state = TodayUiState(
                anchor = today,
                today = today,
                zone = KYIV,
                now = now,
                cached = mapOf(today to Cached(day, loadedAt)),
                pendingCount = 1,
            ),
            onDayShown = {},
            onRefresh = {},
        )
    }

    @Test
    fun week() = compose.assertDrawnInEveryScheme(name = "week", accent = { secondaryContainer }) {
        WeekScreen(
            state = WeekUiState(
                anchor = today,
                today = today,
                zone = KYIV,
                now = now,
                cached = (0L..4L).associate { offset ->
                    val date = today.plusDays(offset)
                    date to Cached(TestCalendar.day(date, TestCalendar.appointment("w$offset", date, 10 + offset.toInt())), loadedAt)
                },
            ),
            onWeekShown = {},
            onRefresh = {},
        )
    }

    @Test
    fun appointmentDetails() = compose.assertDrawnInEveryScheme(name = "appointment", accent = { primary }) {
        AppointmentDetailsScreen(
            state = AppointmentDetailsUiState(
                zone = KYIV,
                today = today,
                now = now,
                isLoading = false,
                appointment = Appointment(
                    id = "a3",
                    status = AppointmentStatus.Pending,
                    startsAt = today.atTime(15, 0).atZone(KYIV).toOffsetDateTime(),
                    endsAt = today.atTime(16, 0).atZone(KYIV).toOffsetDateTime(),
                    clientName = "Надія",
                    clientPhone = "+380671234567",
                    items = listOf(AppointmentItem(serviceId = "s1", name = "Манікюр", kind = ServiceKind.Main, durationMin = 60, price = Money(65_000, "UAH"))),
                    totalPrice = Money(65_000, "UAH"),
                    clientComment = "Буду на 5 хвилин раніше",
                    staffNote = null,
                    version = 1,
                ),
            ),
        )
    }
}
