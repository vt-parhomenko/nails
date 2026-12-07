package ua.nails.feature.schedule

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import java.time.Instant
import java.time.LocalDate
import java.time.LocalTime
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Cached
import ua.nails.core.model.CancelReason
import ua.nails.core.model.ClientChoice
import ua.nails.core.model.DayView
import ua.nails.core.model.Money
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.testing.TestCalendar
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.NetworkStatus
import ua.nails.core.ui.network.TAG_OFFLINE_BANNER

/**
 * The real screens offline (architecture 10.7, plan 1.4.2): "Сьогодні" and "Тиждень" show the last loaded data under
 * the banner, and every button that changes data — appointment actions, booking, the form — is inactive.
 * Robolectric SDK 36.
 */
@RunWith(RobolectricTestRunner::class)
class ScheduleOfflineUiTest {
    @get:Rule
    val compose = createComposeRule()

    private val today = LocalDate.of(2026, 12, 7)
    private val loadedAt = Instant.parse("2026-12-07T07:05:00Z")

    // 08:30 in Kyiv: the working day is ahead.
    private val now = Instant.parse("2026-12-07T06:30:00Z")

    private fun appointment(status: AppointmentStatus, hour: Int = 15) = Appointment(
        id = "a1",
        status = status,
        startsAt = today.atTime(hour, 0).atZone(KYIV).toOffsetDateTime(),
        endsAt = today.atTime(hour + 1, 0).atZone(KYIV).toOffsetDateTime(),
        clientName = "Олена",
        clientPhone = "+380671234567",
        items = emptyList(),
        totalPrice = Money(65_000, "UAH"),
        clientComment = null,
        staffNote = null,
        version = 2,
    )

    @Test
    fun todayOfflineShowsTheCacheWithoutBookingButtons() {
        var online by mutableStateOf(false)
        val state = TodayUiState(
            anchor = today,
            today = today,
            zone = KYIV,
            now = now,
            cached = mapOf(today to Cached(TestCalendar.day(today, TestCalendar.appointment("a1", today, 10)), loadedAt)),
            dayView = DayView.List,
        )
        var booked: LocalTime? = null
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online)) {
                    TodayScreen(
                        state = state,
                        onDayShown = {},
                        onRefresh = {},
                        actions = TodayActions(onNewAppointment = { _, free -> booked = free?.start?.toLocalTime() }),
                    )
                }
            }
        }

        compose.onNodeWithText("Немає зв’язку · оновлено о 09:05").assertExists()
        compose.onNodeWithText("Олена").assertExists()
        compose.onNodeWithTag(TAG_NEW_APPOINTMENT).assertDoesNotExist()
        compose.onNodeWithTag(TAG_FREE_PREFIX + "09:00").assertIsNotEnabled()

        online = true
        compose.onNodeWithTag(TAG_OFFLINE_BANNER).assertDoesNotExist()
        compose.onNodeWithTag(TAG_NEW_APPOINTMENT).assertExists()
        compose.onNodeWithTag(TAG_FREE_PREFIX + "09:00").assertIsEnabled().performClick()
        assertEquals(LocalTime.of(9, 0), booked)
    }

    @Test
    fun shareIsOnTheRootTodayAndWorksOffline() {
        var dayFromWeek by mutableStateOf(false)
        var shares = 0
        val state = TodayUiState(
            anchor = today,
            today = today,
            zone = KYIV,
            now = now,
            cached = mapOf(today to Cached(TestCalendar.day(today), loadedAt)),
        )
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(isOnline = false)) {
                    TodayScreen(
                        state = state,
                        onDayShown = {},
                        onRefresh = {},
                        isDayOpenedFromWeek = dayFromWeek,
                        actions = TodayActions(onShare = { shares++ }),
                    )
                }
            }
        }

        // «Поділитись» reads the stored links (plan 1.4.10), so offline it stays.
        compose.onNodeWithContentDescription("Поділитись").assertIsEnabled().performClick()
        assertEquals(1, shares)

        // One button in the app: on the root «Сьогодні», not on a day opened from the week.
        dayFromWeek = true
        compose.onNodeWithTag(TAG_SHARE).assertDoesNotExist()
    }

    @Test
    fun weekOfflineShowsTheCachedDays() {
        val state = WeekUiState(
            anchor = today,
            today = today,
            zone = KYIV,
            now = now,
            cached = mapOf(
                today to Cached(TestCalendar.day(today, TestCalendar.appointment("a1", today, 10), TestCalendar.appointment("a2", today, 12)), loadedAt),
                today.plusDays(1) to Cached(TestCalendar.day(today.plusDays(1)), loadedAt),
            ),
        )
        var opened: LocalDate? = null
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(false)) {
                    WeekScreen(state = state, onWeekShown = {}, onRefresh = {}, onOpenDay = { opened = it })
                }
            }
        }

        compose.onNodeWithText("Немає зв’язку · оновлено о 09:05").assertExists()
        compose.onNodeWithContentDescription("Понеділок, 7 грудня: записів — 2").assertExists()
        compose.onNodeWithContentDescription("Вівторок, 8 грудня: записів — 0").assertExists()
        compose.onNodeWithContentDescription("Середа, 9 грудня: ще не завантажено").assertExists()
        compose.onNodeWithTag(TAG_WEEK_DAY_PREFIX + today).performClick()
        assertEquals("a day opens even offline: it is cached", today, opened)
    }

    @Test
    fun detailsOfflineDisableEveryChange() {
        var online by mutableStateOf(false)
        val state = AppointmentDetailsUiState(zone = KYIV, today = today, now = now, appointment = appointment(AppointmentStatus.Pending), isLoading = false)
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online)) {
                    AppointmentDetailsScreen(state = state)
                }
            }
        }

        compose.onNodeWithTag(TAG_OFFLINE_BANNER).assertExists()
        listOf(DetailsAction.Confirm, DetailsAction.Decline, DetailsAction.Reschedule, DetailsAction.Cancel).forEach {
            compose.onNodeWithTag(TAG_ACTION_PREFIX + it.name).assertIsNotEnabled()
        }
        compose.onNodeWithTag(TAG_DETAILS).performScrollToNode(hasTestTag(TAG_EDIT_NOTE))
        compose.onNodeWithTag(TAG_EDIT_NOTE).assertIsNotEnabled()

        online = true
        compose.onNodeWithTag(TAG_ACTION_PREFIX + DetailsAction.Confirm.name).assertIsEnabled()
        compose.onNodeWithTag(TAG_EDIT_NOTE).assertIsEnabled()
    }

    @Test
    fun detailsNeverLoadedShowTheCachedBlockWithInactiveActions() {
        val state = AppointmentDetailsUiState(
            zone = KYIV,
            today = today,
            now = now,
            cached = TestCalendar.appointment("a1", today, 15, status = AppointmentStatus.Pending),
            isLoading = false,
            loadError = UserError.Network,
        )
        compose.setContent {
            NailsTheme {
                // Even if the network came back, a change needs the loaded appointment (its version).
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(true)) { AppointmentDetailsScreen(state = state) }
            }
        }

        compose.onNodeWithTag(TAG_DETAILS_CACHED).assertExists()
        compose.onNodeWithText("Очікує підтвердження").assertExists()
        compose.onNodeWithTag(TAG_ACTION_PREFIX + DetailsAction.Confirm.name).assertIsNotEnabled()
    }

    @Test
    fun clientRowOpensTheClientCard() {
        var opened: String? = null
        val state = AppointmentDetailsUiState(
            zone = KYIV,
            today = today,
            now = now,
            appointment = appointment(AppointmentStatus.Confirmed).copy(clientId = "c1"),
            isLoading = false,
        )
        compose.setContent { NailsTheme { AppointmentDetailsScreen(state = state, onOpenClient = { opened = it }) } }

        compose.onNodeWithTag(TAG_DETAILS_CLIENT).performClick()

        assertEquals("c1", opened)
    }

    @Test
    fun cancelAsksForTheReasonAndNotification() {
        val actions = mutableListOf<AppointmentAction>()
        val state = AppointmentDetailsUiState(zone = KYIV, today = today, now = now, appointment = appointment(AppointmentStatus.Confirmed), isLoading = false)
        compose.setContent { NailsTheme { AppointmentDetailsScreen(state = state, onAction = { actions += it }) } }

        compose.onNodeWithTag(TAG_ACTION_PREFIX + DetailsAction.Cancel.name).performClick()
        compose.onNodeWithTag(TAG_CANCEL_REASON_PREFIX + CancelReason.MasterUnavailable.name).performClick()
        compose.onNodeWithTag(TAG_NOTIFY_CLIENT).performClick()
        compose.onNodeWithTag(TAG_DIALOG_CONFIRM).performClick()

        assertEquals(listOf<AppointmentAction>(AppointmentAction.Cancel(CancelReason.MasterUnavailable, notifyClient = false)), actions)
    }

    @Test
    fun completeOffersTheTotalAsThePaidAmount() {
        val actions = mutableListOf<AppointmentAction>()
        val started = appointment(AppointmentStatus.Confirmed, hour = 8)
        val state = AppointmentDetailsUiState(zone = KYIV, today = today, now = now, appointment = started, isLoading = false)
        compose.setContent { NailsTheme { AppointmentDetailsScreen(state = state, onAction = { actions += it }) } }

        compose.onNodeWithTag(TAG_ACTION_PREFIX + DetailsAction.Complete.name).performClick()
        compose.onNodeWithTag(TAG_DIALOG_CONFIRM).performClick()

        assertEquals(listOf<AppointmentAction>(AppointmentAction.Complete(65_000)), actions)
    }

    @Test
    fun formOfflineCannotBeSent() {
        var online by mutableStateOf(false)
        val state = AppointmentFormUiState(
            isLoading = false,
            zone = KYIV,
            today = today,
            now = now,
            client = ClientChoice.New("Лена", null),
            services = listOf(Service("svc", ServiceKind.Main, "Манікюр", 60, Money(50_000, "UAH"), false, true, 1, emptyList())),
            serviceId = "svc",
            date = today,
            time = LocalTime.of(11, 0),
            slots = SlotsState.Loaded(emptyList(), null),
        )
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online)) { AppointmentFormScreen(state = state) }
            }
        }

        compose.onNodeWithTag(TAG_SUBMIT).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_OFF_GRID_WARNING).assertExists()
        online = true
        compose.onNodeWithTag(TAG_SUBMIT).assertIsEnabled()
    }
}
