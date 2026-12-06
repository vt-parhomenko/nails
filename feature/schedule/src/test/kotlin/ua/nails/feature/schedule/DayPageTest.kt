package ua.nails.feature.schedule

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Money

/** Robolectric (SDK 36, see robolectric.properties) Compose tests of the day list and the top bar. */
@RunWith(RobolectricTestRunner::class)
class DayPageTest {
    @get:Rule
    val compose = createComposeRule()

    private val kyiv = ZoneId.of("Europe/Kyiv")

    @Test
    fun rendersAppointmentsInTenantTimeZone() {
        compose.setContent {
            NailsTheme {
                DayPage(
                    day = DayUiState(
                        DayContent.Loaded(
                            listOf(
                                Appointment(
                                    id = "1",
                                    status = AppointmentStatus.Pending,
                                    // 08:00 UTC = 10:00 in Kyiv (winter, UTC+2)
                                    startsAt = OffsetDateTime.parse("2026-12-07T08:00:00Z"),
                                    endsAt = OffsetDateTime.parse("2026-12-07T09:30:00Z"),
                                    clientName = "Олена",
                                    clientPhone = null,
                                    services = listOf("Манікюр", "Дизайн"),
                                    totalPrice = Money(65_050, "UAH"),
                                    clientComment = null,
                                    staffNote = null,
                                ),
                            ),
                        ),
                    ),
                    zone = kyiv,
                    onRefresh = {},
                )
            }
        }

        compose.onNodeWithContentDescription("з 10:00 до 11:30").assertExists()
        compose.onNodeWithText("Олена").assertExists()
        compose.onNodeWithText("Манікюр, Дизайн").assertExists()
        compose.onNodeWithText("650,50 ₴").assertExists()
        compose.onNodeWithText("Очікує підтвердження").assertExists()
    }

    @Test
    fun emptyAndErrorStates() {
        var retries = 0
        var day by mutableStateOf(DayUiState(DayContent.Loaded(emptyList())))
        compose.setContent { NailsTheme { DayPage(day = day, zone = kyiv, onRefresh = { retries++ }) } }

        compose.onNodeWithText("На цей день записів немає").assertExists()

        day = DayUiState(DayContent.Failed(DayError.Network))
        compose.onNodeWithText("Немає зв’язку із сервером. Потягніть униз, щоб оновити.").assertExists()
        compose.onNodeWithText("Повторити").performClick()
        assertEquals(1, retries)
    }

    @Test
    fun topBarNamesTheDayAndOffersToReturnToToday() {
        val today = LocalDate.of(2026, 12, 6)
        compose.setContent {
            NailsTheme {
                TodayScreen(
                    state = TodayUiState(anchor = today, today = today, zone = kyiv),
                    onDayShown = {},
                    onRefresh = {},
                    onLogout = {},
                )
            }
        }

        compose.onNodeWithText("Сьогодні").assertExists()
        compose.onNodeWithText("6 грудня").assertExists()
    }
}
