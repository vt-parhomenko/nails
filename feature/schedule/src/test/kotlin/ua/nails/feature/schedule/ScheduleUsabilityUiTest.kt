package ua.nails.feature.schedule

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import java.time.Instant
import java.time.LocalDate
import java.time.LocalTime
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.Cached
import ua.nails.core.model.ClientChoice
import ua.nails.core.model.DayView
import ua.nails.core.model.Money
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.testing.TestCalendar
import ua.nails.core.testing.TestCalendar.KYIV

/**
 * The review of how clear the day screen and the booking form are (2026-12-07): the day is changed with arrows too,
 * not only by a swipe; the booking button says what it does; a disabled «Записати» says what is still to choose.
 * Robolectric SDK 36.
 */
@RunWith(RobolectricTestRunner::class)
class ScheduleUsabilityUiTest {
    @get:Rule
    val compose = createComposeRule()

    private val today = LocalDate.of(2026, 12, 7)
    private val now = Instant.parse("2026-12-07T08:00:00Z")

    @Test
    fun arrowsChangeTheDayAsASwipeDoes() {
        val shown = mutableListOf<LocalDate>()
        compose.setContent {
            NailsTheme {
                TodayScreen(
                    state = TodayUiState(
                        anchor = today,
                        today = today,
                        zone = KYIV,
                        now = now,
                        cached = mapOf(today to Cached(TestCalendar.day(today), now)),
                        dayView = DayView.List,
                    ),
                    onDayShown = { shown += it },
                    onRefresh = {},
                )
            }
        }

        compose.onNodeWithText("Новий запис", useUnmergedTree = true).assertExists()
        compose.onNodeWithTag(TAG_NEXT_DAY).performClick()
        compose.waitForIdle()
        compose.onNodeWithText("Завтра").assertExists()
        compose.onNodeWithTag(TAG_PREVIOUS_DAY).performClick()
        compose.waitForIdle()
        compose.onNodeWithTag(TAG_PREVIOUS_DAY).performClick()
        compose.waitForIdle()
        compose.onNodeWithText("Вчора").assertExists()
        assertEquals(listOf(today, today.plusDays(1), today, today.minusDays(1)), shown)
    }

    @Test
    fun aDisabledBookingButtonSaysWhatIsStillToChoose() {
        val service = Service("svc", ServiceKind.Main, "Манікюр", 60, Money(50_000, "UAH"), false, true, 1, emptyList())
        var state by mutableStateOf(
            AppointmentFormUiState(isLoading = false, zone = KYIV, today = today, now = now, services = listOf(service), date = today),
        )
        compose.setContent { NailsTheme { AppointmentFormScreen(state = state) } }

        compose.onNodeWithText("Ще треба обрати: клієнта, послугу, час").assertExists()
        compose.onNodeWithTag(TAG_SUBMIT).assertIsNotEnabled()

        state = state.copy(client = ClientChoice.Existing("c1", "Олена", null), serviceId = "svc")
        compose.onNodeWithText("Ще треба обрати: час").assertExists()

        state = state.copy(time = LocalTime.of(11, 0))
        compose.onNodeWithTag(TAG_MISSING).assertDoesNotExist()
        compose.onNodeWithTag(TAG_SUBMIT).assertIsEnabled()
    }
}
