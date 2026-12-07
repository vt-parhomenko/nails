package ua.nails.feature.schedule

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.test.junit4.v2.createComposeRule
import java.time.Instant
import java.time.LocalDate
import java.time.LocalTime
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
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.ClientChoice
import ua.nails.core.model.DayView
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.model.Money
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.Slot
import ua.nails.core.testing.TestCalendar
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.testing.TestDemoDay
import ua.nails.core.testing.TestDemoDay.only
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.NetworkStatus
import ua.nails.core.ui.tenant.LocalTenantUi
import ua.nails.core.testing.assertDrawnInEveryScheme

/**
 * Screenshot tests of plan 1.4.12: «Сьогодні» (past, current, pending and upcoming appointments), «Тиждень» and the
 * appointment details in every color scheme, light and dark. Plan 1.4.13: the day grid on the demo account's real
 * answers (`TestDemoDay`) — the busy day of nine appointments with a break and holes, a quiet day with seats open for
 * clients and held back, the recorded "today" with every reason, a day in progress offline and the studio's two
 * masters. A 360 × 640 dp phone: the busy day must fit without scrolling.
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
                dayView = DayView.List,
            ),
            onDayShown = {},
            onRefresh = {},
        )
    }

    // 2026-12-07 01:14 in Kyiv: when the demo answers were recorded.
    private val recordedAt = Instant.parse("2026-12-06T23:14:00Z")

    private fun gridState(date: LocalDate, calendar: Map<LocalDate, CalendarDay>, slots: CalendarSlots?, at: Instant = recordedAt, today: LocalDate = TestDemoDay.TODAY) =
        TodayUiState(
            anchor = date,
            today = today,
            zone = KYIV,
            now = at,
            cached = mapOf(date to Cached(calendar.getValue(date), recordedAt)),
            slots = slots?.let { mapOf(date to it.only(date)) }.orEmpty(),
            slotLoads = if (slots == null) mapOf(date to SlotLoad(offline = true)) else emptyMap(),
            knownSteps = mapOf(TestDemoDay.STAFF_ID to KnownStep(45, 45)),
        )

    @Test
    fun gridBusyDay() = compose.assertDrawnInEveryScheme(name = "today-grid", accent = { secondaryContainer }) {
        TodayScreen(state = gridState(TestDemoDay.GRID_DAY, TestDemoDay.calendar, TestDemoDay.slots), onDayShown = {}, onRefresh = {})
    }

    @Test
    fun gridQuietDay() = compose.assertDrawnInEveryScheme(name = "today-grid-quiet", accent = { primary }) {
        TodayScreen(state = gridState(TestDemoDay.QUIET_DAY, TestDemoDay.calendar, TestDemoDay.slots), onDayShown = {}, onRefresh = {})
    }

    @Test
    fun gridRecordedToday() = compose.assertDrawnInEveryScheme(name = "today-grid-reasons", accent = { primary }) {
        TodayScreen(
            state = gridState(TestDemoDay.TODAY, TestDemoDay.todayCalendar, TestDemoDay.todaySlots, at = TestDemoDay.todaySlots.asOf.toInstant()),
            onDayShown = {},
            onRefresh = {},
        )
    }

    @Test
    fun gridDayInProgressOffline() = compose.assertDrawnInEveryScheme(name = "today-grid-offline", accent = { primaryContainer }) {
        CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(isOnline = false)) {
            TodayScreen(
                // 10:40 on the quiet day: Ірина's appointment is in progress, the morning is over.
                state = gridState(TestDemoDay.QUIET_DAY, TestDemoDay.calendar, slots = null, at = Instant.parse("2026-12-08T08:40:00Z"), today = TestDemoDay.QUIET_DAY),
                onDayShown = {},
                onRefresh = {},
            )
        }
    }

    @Test
    fun gridStudio() = compose.assertDrawnInEveryScheme(name = "today-grid-studio", accent = { primary }) {
        val owner = TenantUi(TenantMode.Studio, MembershipRole.Owner, staff = TestDemoDay.STUDIO_STAFF)
        CompositionLocalProvider(LocalTenantUi provides owner) {
            TodayScreen(
                state = gridState(TestDemoDay.QUIET_DAY, TestDemoDay.studioCalendar, TestDemoDay.studioSlots).copy(tenantUi = owner),
                onDayShown = {},
                onRefresh = {},
            )
        }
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

    /** «Новий запис» opened from a free seat at 11:30: the client is chosen, the service picked, the windows loaded. */
    @Test
    fun newAppointment() = compose.assertDrawnInEveryScheme(name = "appointment-form", accent = { primary }) {
        val service = Service("svc", ServiceKind.Main, "Експрес-манікюр", 45, Money(40_000, "UAH"), false, true, 1, emptyList())
        val other = Service("svc2", ServiceKind.Main, "Манікюр з гель-лаком", 90, Money(65_000, "UAH"), false, true, 2, emptyList())
        fun slot(hour: Int, minute: Int, recommended: Boolean) = today.atTime(hour, minute).atZone(KYIV).toOffsetDateTime().let {
            Slot(it, it.plusMinutes(45), recommended, emptyList())
        }
        AppointmentFormScreen(
            state = AppointmentFormUiState(
                isLoading = false,
                zone = KYIV,
                today = today,
                now = now,
                client = ClientChoice.Existing("c1", "Олена Демо", "+380671234567"),
                services = listOf(service, other),
                serviceId = "svc",
                date = today,
                time = LocalTime.of(12, 15),
                slots = SlotsState.Loaded(listOf(slot(12, 15, true), slot(14, 0, false), slot(14, 45, true), slot(17, 15, false)), null),
            ),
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
