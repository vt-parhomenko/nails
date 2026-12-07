package ua.nails.feature.schedule

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Cached
import ua.nails.core.model.DayView
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.StaffDay
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.StaffMember
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.testing.TestCalendar
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.NetworkStatus
import ua.nails.core.ui.network.TAG_OFFLINE_BANNER
import ua.nails.core.ui.tenant.LocalTenantUi

/** Robolectric (SDK 36, see robolectric.properties) Compose tests of the day list and the top bar. */
@RunWith(RobolectricTestRunner::class)
class DayPageTest {
    @get:Rule
    val compose = createComposeRule()

    private val kyiv = ZoneId.of("Europe/Kyiv")

    /** A day of all masters in [blocks] (no working hours, as a studio owner's "Усі"), seen long after it. */
    private fun loaded(vararg blocks: CalendarAppointment): DayUiState {
        val staffIds = blocks.map { it.staffId }.distinct().ifEmpty { listOf("s1", "s2") }
        val day = CalendarDay(
            LocalDate.of(2026, 12, 7),
            staffIds.map { id -> StaffDay(id, emptyList(), emptyList(), blocks.filter { it.staffId == id }) },
        )
        return DayUiState(DayContent.Loaded(buildTimeline(day, staffId = null, now = Instant.parse("2026-12-01T00:00:00Z"), isToday = false)))
    }

    private fun block(id: String = "1", staffId: String = "s1") = CalendarAppointment(
        id = id,
        staffId = staffId,
        status = AppointmentStatus.Pending,
        // 08:00 UTC = 10:00 in Kyiv (winter, UTC+2)
        startsAt = OffsetDateTime.parse("2026-12-07T08:00:00Z"),
        endsAt = OffsetDateTime.parse("2026-12-07T09:30:00Z"),
        bufferBeforeMin = 0,
        bufferAfterMin = 15,
        clientName = "Олена",
        serviceNames = listOf("Манікюр", "Дизайн"),
    )

    @Test
    fun rendersAppointmentsInTenantTimeZone() {
        compose.setContent {
            NailsTheme { DayPage(day = loaded(block()), zone = kyiv, onRefresh = {}) }
        }

        compose.onNodeWithContentDescription("з 10:00 до 11:30").assertExists()
        compose.onNodeWithText("Олена").assertExists()
        compose.onNodeWithText("Манікюр, Дизайн").assertExists()
        compose.onNodeWithText("Очікує підтвердження").assertExists()
    }

    @Test
    fun studioOwnerSeesWhoseAppointmentItIsAndAMasterDoesNot() {
        val staff = listOf(StaffMember("s1", "Олена"), StaffMember("s2", "Ірина"))
        var tenantUi by mutableStateOf(TenantUi(TenantMode.Studio, MembershipRole.Owner, "s1", staff))
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalTenantUi provides tenantUi) {
                    DayPage(day = loaded(block(staffId = "s2"), block(id = "2", staffId = "s1")), zone = kyiv, onRefresh = {})
                }
            }
        }

        compose.onNodeWithText("Ірина").assertExists()
        tenantUi = TenantUi(TenantMode.Studio, MembershipRole.Master, "s2", staff.drop(1))
        compose.onNodeWithText("Ірина").assertDoesNotExist()
    }

    @Test
    fun emptyAndErrorStates() {
        var retries = 0
        var day by mutableStateOf(loaded())
        compose.setContent { NailsTheme { DayPage(day = day, zone = kyiv, onRefresh = { retries++ }) } }

        compose.onNodeWithText("На цей день записів немає").assertExists()

        day = DayUiState(DayContent.Failed(UserError.Network))
        compose.onNodeWithText("Немає зв’язку із сервером. Перевірте інтернет.").assertExists()
        compose.onNodeWithText("Повторити").performClick()
        assertEquals(1, retries)
    }

    @Test
    fun topBarNamesTheDayAndOffersToReturnToToday() {
        val today = LocalDate.of(2026, 12, 6)
        compose.setContent {
            NailsTheme {
                TodayScreen(state = TodayUiState(anchor = today, today = today, zone = kyiv), onDayShown = {}, onRefresh = {})
            }
        }

        compose.onNodeWithText("Сьогодні").assertExists()
        compose.onNodeWithText("6 грудня").assertExists()
    }

    @Test
    fun offlineTheCachedDayIsShownUnderTheBanner() {
        val today = LocalDate.of(2026, 12, 7)
        val state = TodayUiState(
            anchor = today,
            today = today,
            zone = kyiv,
            cached = mapOf(today to Cached(TestCalendar.day(today, TestCalendar.appointment("a1", today, 10)), Instant.parse("2026-12-07T12:32:00Z"))),
            dayView = DayView.List,
        )
        var online by mutableStateOf(false)
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online)) {
                    TodayScreen(state = state, onDayShown = {}, onRefresh = {})
                }
            }
        }

        compose.onNodeWithText("Немає зв’язку · оновлено о 14:32").assertExists()
        compose.onNodeWithText("Олена").assertExists()
        online = true
        compose.onNodeWithTag(TAG_OFFLINE_BANNER).assertDoesNotExist()
    }
}
