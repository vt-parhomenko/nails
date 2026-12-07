package ua.nails.feature.widget

import android.content.Context
import android.content.Intent
import androidx.compose.runtime.Composable
import androidx.core.net.toUri
import androidx.glance.GlanceTheme
import androidx.glance.action.actionParametersOf
import androidx.glance.appwidget.testing.unit.assertHasStartActivityClickAction
import androidx.glance.appwidget.testing.unit.hasRunCallbackClickAction
import androidx.glance.appwidget.testing.unit.hasStartActivityClickAction
import androidx.glance.appwidget.testing.unit.runGlanceAppWidgetUnitTest
import androidx.glance.testing.unit.hasAnyDescendant
import androidx.glance.testing.unit.hasText
import androidx.glance.testing.unit.hasTextEqualTo
import androidx.test.core.app.ApplicationProvider
import java.time.Instant
import java.time.LocalDate
import java.time.LocalTime
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import ua.nails.core.designsystem.theme.NailsWidgetTokens
import ua.nails.core.model.Appearance
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Cached
import ua.nails.core.model.Session
import ua.nails.core.testing.TestCalendar
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.testing.TestCalendar.appointment

/**
 * The widget's composables on Glance's unit test host (Robolectric SDK 36): texts and what each tap does. The uk
 * locale gives Ukrainian plural forms («2 записи»), as on a phone set to Ukrainian.
 */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "uk")
class ScheduleWidgetContentTest {
    private val context = ApplicationProvider.getApplicationContext<Context>()
    private val today = LocalDate.of(2026, 12, 7)
    private val now = today.atTime(10, 30).atZone(KYIV).toInstant()
    private val session = Session(userName = "Олена", tenantName = "Студія", timeZone = KYIV, key = "k1")
    private val days = listOf(
        TestCalendar.day(
            today,
            appointment("a1", today, 9, client = "Ірина"),
            appointment("a2", today, 11, client = "Олена", services = listOf("Манікюр"), status = AppointmentStatus.Pending),
        ),
        TestCalendar.day(today.plusDays(1), appointment("b1", today.plusDays(1), 10, client = "Марія")),
    ).associate { it.date to Cached(it, Instant.parse("2026-12-07T08:15:00Z")) }

    private fun state(mode: ScheduleWidgetMode, session: Session? = this.session) = scheduleWidgetState(session, mode, days, now)

    @Test
    fun signedOutShowsOnlyTheSignIn() = runGlanceAppWidgetUnitTest {
        setContext(context)
        provideComposable { Themed { ScheduleWidgetContent(ScheduleWidgetState.SignedOut, FakeLinks) } }

        onNode(hasText("Увійдіть у застосунок")).assertExists()
        onNode(hasTextEqualTo("Увійдіть")).assertExists()
        onNode(hasStartActivityClickAction(FakeLinks.app(context))).assertExists()
        for (personal in listOf("Ірина", "Олена", "Манікюр", "Марія", "09:00", "Сьогодні")) {
            onAllNodes(hasText(personal)).assertCountEquals(0)
        }
    }

    @Test
    fun todayShowsAppointmentsFreeTimeAndWhenItWasLoaded() = runGlanceAppWidgetUnitTest {
        setContext(context)
        setAppWidgetSize(NailsWidgetTokens.regularSize)
        provideComposable { Themed { ScheduleWidgetContent(state(ScheduleWidgetMode.Today), FakeLinks) } }

        onNode(hasText("Понеділок, 7 грудня")).assertExists().assertHasStartActivityClickAction(FakeLinks.day(context, today))
        onNode(hasText("09:00–10:00")).assertExists()
        // The client's name: in the strip of the day and in the list.
        onAllNodes(hasTextEqualTo("Ірина")).assertCountEquals(2)
        onNode(hasText("Манікюр · Очікує підтвердження")).assertExists()
        onNode(hasText("10:30–11:00")).assertExists()
        onAllNodes(hasText("Вільно")).assertCountEquals(3)
        onNode(hasText("Оновлено о 10:15")).assertExists()
        // A tap on an appointment opens it in the app.
        onAllNodes(hasAnyDescendant(hasText("Олена")) and hasStartActivityClickAction(FakeLinks.appointment(context, "a2"))).assertCountEquals(2)
        onAllNodes(hasAnyDescendant(hasText("Ірина")) and hasStartActivityClickAction(FakeLinks.appointment(context, "a1"))).assertCountEquals(2)
        // Free time opens the day.
        onAllNodes(hasAnyDescendant(hasText("Вільно")) and hasStartActivityClickAction(FakeLinks.day(context, today))).assertCountEquals(3)
    }

    @Test
    fun modeTabsSwitchTheModeOfThisWidget() = runGlanceAppWidgetUnitTest {
        setContext(context)
        setAppWidgetSize(NailsWidgetTokens.regularSize)
        provideComposable { Themed { ScheduleWidgetContent(state(ScheduleWidgetMode.Today), FakeLinks) } }

        for (mode in ScheduleWidgetMode.entries) {
            val label = when (mode) {
                ScheduleWidgetMode.Today -> "Сьогодні"
                ScheduleWidgetMode.Tomorrow -> "Завтра"
                ScheduleWidgetMode.Week -> "Тиждень"
            }
            onNode(hasRunCallbackClickAction<SelectScheduleWidgetMode>(actionParametersOf(MODE_PARAMETER to mode.key)))
                .assert(hasAnyDescendant(hasText(label)))
        }
    }

    @Test
    fun aRegularWidgetHasTheRefreshButton() = runGlanceAppWidgetUnitTest {
        setContext(context)
        setAppWidgetSize(NailsWidgetTokens.regularSize)
        provideComposable { Themed { ScheduleWidgetContent(state(ScheduleWidgetMode.Today), FakeLinks) } }
        onAllNodes(hasRunCallbackClickAction<RefreshScheduleWidget>()).assertCountEquals(1)
    }

    @Test
    fun aCompactWidgetLeavesTheRefreshButtonOut() = runGlanceAppWidgetUnitTest {
        setContext(context)
        setAppWidgetSize(NailsWidgetTokens.compactSize)
        provideComposable { Themed { ScheduleWidgetContent(state(ScheduleWidgetMode.Today), FakeLinks) } }
        onAllNodes(hasRunCallbackClickAction<RefreshScheduleWidget>()).assertCountEquals(0)
    }

    @Test
    fun tomorrowShowsTheNextDay() = runGlanceAppWidgetUnitTest {
        setContext(context)
        provideComposable { Themed { ScheduleWidgetContent(state(ScheduleWidgetMode.Tomorrow), FakeLinks) } }

        onNode(hasText("Вівторок, 8 грудня")).assertExists()
        onAllNodes(hasTextEqualTo("Марія")).assertCountEquals(2)
        onAllNodes(hasText("Ірина")).assertCountEquals(0)
    }

    @Test
    fun weekShowsCountsAndOccupancyAndOpensTheDay() = runGlanceAppWidgetUnitTest {
        setContext(context)
        provideComposable { Themed { ScheduleWidgetContent(state(ScheduleWidgetMode.Week), FakeLinks) } }

        onNode(hasText("7–13 грудня")).assertExists().assertHasStartActivityClickAction(FakeLinks.week(context, today))
        onNode(hasText("Пн 7")).assertExists()
        onNode(hasText("2 записи")).assertExists()
        onNode(hasText("25%")).assertExists()
        onNode(hasText("1 запис")).assertExists()
        onAllNodes(hasText("Не завантажено")).assertCountEquals(5)
        onNode(hasAnyDescendant(hasText("Пн 7")) and hasStartActivityClickAction(FakeLinks.day(context, today))).assertExists()
        // No names in the week mode.
        onAllNodes(hasText("Ірина")).assertCountEquals(0)
    }

    @Test
    fun aDayNotLoadedYetSaysSo() = runGlanceAppWidgetUnitTest {
        setContext(context)
        val empty = scheduleWidgetState(session, ScheduleWidgetMode.Tomorrow, emptyMap(), now)
        provideComposable { Themed { ScheduleWidgetContent(empty, FakeLinks) } }

        onNode(hasText("ще не завантажено")).assertExists()
        onAllNodes(hasText("Оновлено")).assertCountEquals(0)
    }

    @Composable
    private fun Themed(content: @Composable () -> Unit) = GlanceTheme(colors = widgetColors(Appearance()), content = content)
}

/** Links with a distinct data URI each, so tests can tell the intents apart (`Intent.filterEquals`). */
internal object FakeLinks : ScheduleWidgetLinks {
    override fun app(context: Context) = intent("app")

    override fun appointment(context: Context, id: String) = intent("appointment/$id")

    override fun day(context: Context, date: LocalDate) = intent("day/$date")

    override fun week(context: Context, date: LocalDate) = intent("week/$date")

    override fun book(context: Context, date: LocalDate, time: LocalTime, staffId: String) = intent("book/$date/$time/$staffId")

    private fun intent(path: String) = Intent(Intent.ACTION_VIEW, "nails-test://$path".toUri())
}
