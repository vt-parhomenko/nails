package ua.nails.feature.schedule

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onAllNodesWithText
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
import org.robolectric.annotation.Config
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.Cached
import ua.nails.core.model.DayView
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Money
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.testing.TestDemoDay
import ua.nails.core.testing.TestDemoDay.KYIV
import ua.nails.core.testing.TestDemoDay.only
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.NetworkStatus
import ua.nails.core.ui.tenant.LocalTenantUi

/**
 * The day grid of plan 1.4.13 on the demo account's real answers: taps lead to the right screens with the right
 * time, the summary, the legend and the reasons show, offline only appointments open; the list stays the second view.
 * Robolectric SDK 36, a 393 dp phone.
 */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w393dp-h851dp-xxhdpi")
class SlotGridPageTest {
    @get:Rule
    val compose = createComposeRule()

    // 2026-12-07 01:14 in Kyiv: when the answers were recorded.
    private val recordedAt = Instant.parse("2026-12-06T23:14:00Z")
    private val staff = TestDemoDay.STAFF_ID
    private val services = listOf(
        Service("express", ServiceKind.Main, "Експрес-манікюр", 45, Money(30_000, "UAH"), false, true, 0, emptyList()),
        Service("gel", ServiceKind.Main, "Манікюр із покриттям гель-лаком", 90, Money(65_000, "UAH"), false, true, 1, emptyList()),
    )

    private fun state(date: LocalDate, withSlots: Boolean = true) = TodayUiState(
        anchor = date,
        today = TestDemoDay.TODAY,
        zone = KYIV,
        now = recordedAt,
        cached = mapOf(date to Cached(TestDemoDay.calendar.getValue(date), recordedAt)),
        slots = if (withSlots) mapOf(date to TestDemoDay.slots.only(date)) else emptyMap(),
        slotLoads = if (withSlots) emptyMap() else mapOf(date to SlotLoad(offline = true)),
        slotServices = services,
    )

    @Test
    fun tapsLeadToTheRightScreensWithTheRightTime() {
        val date = TestDemoDay.GRID_DAY
        val booked = mutableListOf<Triple<LocalDate, LocalTime, String>>()
        val opened = mutableListOf<String>()
        var schedule = 0
        var chosen: String? = "none"
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(isOnline = true)) {
                    TodayScreen(
                        state = state(date),
                        onDayShown = {},
                        onRefresh = {},
                        onSelectSlotService = { chosen = it },
                        actions = TodayActions(
                            onOpenAppointment = { opened += it },
                            onBookSlot = { day, start, master -> booked += Triple(day, start.atZoneSameInstant(KYIV).toLocalTime(), master) },
                            onOpenSchedule = { schedule++ },
                        ),
                    )
                }
            }
        }

        // The whole day of nine appointments, the break and the holes is on one screen: nothing to scroll to.
        compose.onNodeWithTag(TAG_SEAT_PREFIX + staff + "_11:30").assertIsEnabled().performClick()
        compose.onNodeWithTag(TAG_GAP_PREFIX + staff + "_15:30").performClick()
        assertEquals(listOf(Triple(date, LocalTime.of(11, 30), staff), Triple(date, LocalTime.of(15, 30), staff)), booked)

        compose.onNodeWithTag(TAG_APPOINTMENT_PREFIX + "01a24da2-8ecb-7beb-8cd5-c674c5dce3b4").performClick()
        compose.onNodeWithTag(TAG_APPOINTMENT_PREFIX + "01a24da2-8f8e-7353-a2a9-6be245ac424c").performClick()
        assertEquals(listOf("01a24da2-8ecb-7beb-8cd5-c674c5dce3b4", "01a24da2-8f8e-7353-a2a9-6be245ac424c"), opened)

        compose.onNodeWithTag(TAG_BREAK_PREFIX + staff + "_13:00").performClick()
        assertEquals(1, schedule)

        // Summary: nine appointments, an hour free (11:30–12:15 and 15:30–15:45), one seat open for clients.
        compose.onNodeWithText("9").assertExists()
        compose.onNodeWithText("1 год").assertExists()
        compose.onNodeWithText("Найближче вільне вікно: 11:30–12:15").assertExists()
        compose.onNodeWithText("Перерва: 13:00–14:00").assertExists()
        // Only the states of this day in the legend.
        compose.onNodeWithText("Відкритий для клієнтів").assertExists()
        compose.onNodeWithText("Коротке вікно").assertExists()
        compose.onNodeWithText("Ще не відкритий").assertDoesNotExist()

        compose.onNodeWithText("Відкриті для клієнтів — для послуги «Експрес-манікюр», 45 хв").assertExists()
        compose.onNodeWithTag(TAG_GRID_SERVICE).performClick()
        compose.onNodeWithText("Манікюр із покриттям гель-лаком · 1 год 30 хв").performClick()
        assertEquals("gel", chosen)
    }

    @Test
    fun offlineOnlyAppointmentsOpenAndTheGridSaysWhyThereAreNoStates() {
        val date = TestDemoDay.GRID_DAY
        var online by mutableStateOf(false)
        val opened = mutableListOf<String>()
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online)) {
                    TodayScreen(
                        state = state(date, withSlots = false),
                        onDayShown = {},
                        onRefresh = {},
                        actions = TodayActions(onOpenAppointment = { opened += it }),
                    )
                }
            }
        }

        compose.onNodeWithText("Немає зв’язку: які вікна бачать клієнти, покажемо, коли зв’язок відновиться.").assertExists()
        compose.onNodeWithTag(TAG_NEW_APPOINTMENT).assertDoesNotExist()
        compose.onNodeWithTag(TAG_SEAT_PREFIX + staff + "_11:30").assertIsNotEnabled()
        compose.onNodeWithTag(TAG_GRID_SERVICE).assertDoesNotExist()
        compose.onNodeWithTag(TAG_APPOINTMENT_PREFIX + "01a24da2-8ea0-7d91-b118-9d8feeb37c95").performClick()
        assertEquals(listOf("01a24da2-8ea0-7d91-b118-9d8feeb37c95"), opened)

        online = true
        compose.onNodeWithTag(TAG_SEAT_PREFIX + staff + "_11:30").assertIsEnabled()
    }

    @Test
    fun seatsClientsDoNotSeeYetSayWhy() {
        compose.setContent {
            NailsTheme { TodayScreen(state = state(TestDemoDay.QUIET_DAY), onDayShown = {}, onRefresh = {}) }
        }

        // 09:00 is held back by compaction, 09:15 is offered (the recorded answer).
        compose.onNode(hasTestTag(TAG_SEAT_PREFIX + staff + "_09:00") and hasText("притримано", substring = true), useUnmergedTree = false).assertExists()
        compose.onNode(hasTestTag(TAG_SEAT_PREFIX + staff + "_09:15") and hasText("відкритий", substring = true)).assertExists()
        compose.onNodeWithText("Ще не відкритий").assertExists()
        // Three appointments and three seats open for clients.
        compose.onAllNodesWithText("3").assertCountEquals(2)
        compose.onNodeWithText("Без перерви").assertExists()
    }

    @Test
    fun theListIsTheSecondView() {
        var view: DayView? = null
        compose.setContent {
            NailsTheme {
                TodayScreen(state = state(TestDemoDay.QUIET_DAY), onDayShown = {}, onRefresh = {}, onSelectDayView = { view = it })
            }
        }
        compose.onNodeWithTag(TAG_DAY_VIEW + "_list").performClick()
        assertEquals(DayView.List, view)
    }

    @Test
    fun theStudioOwnerSeesEveryMasterOneUnderAnother() {
        val date = TestDemoDay.QUIET_DAY
        val owner = TenantUi(TenantMode.Studio, MembershipRole.Owner, staff = TestDemoDay.STUDIO_STAFF)
        val booked = mutableListOf<String>()
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalTenantUi provides owner) {
                    TodayScreen(
                        state = TodayUiState(
                            anchor = date,
                            today = TestDemoDay.TODAY,
                            zone = KYIV,
                            now = recordedAt,
                            tenantUi = owner,
                            cached = mapOf(date to Cached(TestDemoDay.studioCalendar.getValue(date), recordedAt)),
                            slots = mapOf(date to TestDemoDay.studioSlots),
                        ),
                        onDayShown = {},
                        onRefresh = {},
                        actions = TodayActions(onBookSlot = { _, start, master -> booked += "$master ${start.toLocalTime()}" }),
                    )
                }
            }
        }

        val (olena, maria) = TestDemoDay.STUDIO_STAFF
        // Both masters have the same reference service: one line for both.
        compose.onNodeWithText("Відкриті для клієнтів — для послуги «Манікюр із покриттям гель-лаком», 1 год 30 хв").assertExists()
        compose.onNodeWithText("Найближче вільне вікно: 09:00–18:00 · Олена").assertExists()
        compose.onNodeWithTag(TAG_SEAT_PREFIX + olena.id + "_09:00").performClick()
        compose.onNodeWithTag(TAG_GRID_LIST).performScrollToNode(hasTestTag(TAG_SEAT_PREFIX + maria.id + "_16:30"))
        compose.onNodeWithTag(TAG_SEAT_PREFIX + maria.id + "_16:30").performClick()
        assertEquals(listOf("${olena.id} 09:00", "${maria.id} 16:30"), booked)
    }
}
