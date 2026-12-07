package ua.nails.feature.widget

import android.appwidget.AppWidgetHostView
import android.content.Context
import android.view.View
import android.view.ViewGroup
import android.widget.AdapterView
import android.widget.RemoteViews
import android.widget.TextView
import androidx.glance.appwidget.compose
import androidx.test.core.app.ApplicationProvider
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import ua.nails.core.designsystem.theme.NailsWidgetTokens
import ua.nails.core.model.Appearance
import ua.nails.core.model.Session
import ua.nails.core.testing.FakeCalendarRepository
import ua.nails.core.testing.FakeCalendarSlotsRepository
import ua.nails.core.testing.TestCalendar
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.testing.TestCalendar.appointment

/**
 * The real [ScheduleWidget] drawn to the RemoteViews the launcher gets (Glance `compose`, Robolectric SDK 36), before
 * and after sign-out: plan 1.4.11 «після виходу з акаунта персональні дані у віджеті не лишаються».
 */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "uk")
class ScheduleWidgetRenderTest {
    private val context = ApplicationProvider.getApplicationContext<Context>()
    private val now = Instant.parse("2026-12-07T08:30:00Z")
    private val today = LocalDate.of(2026, 12, 7)
    private val session = MutableStateFlow<Session?>(Session(userName = "Олена", tenantName = "Студія", timeZone = KYIV, key = "k1"))
    private val calendar = FakeCalendarRepository { now }.apply {
        seed(
            TestCalendar.day(
                today,
                appointment("a1", today, 11, client = "Ірина Коваль", services = listOf("Педикюр")),
                appointment("a2", today, 15, client = "Олена Демо", services = listOf("Манікюр")),
            ),
        )
    }
    private val slots = FakeCalendarSlotsRepository()
    private val data = object : ScheduleWidgetData {
        override val session = this@ScheduleWidgetRenderTest.session
        override val appearance = MutableStateFlow(Appearance())
        override val clock: Clock = Clock.fixed(now, KYIV)

        override fun cachedDays(from: LocalDate, to: LocalDate) = calendar.observeCached(from, to)

        override fun cachedSlots(from: LocalDate, to: LocalDate) = slots.observeCached(from, to)
    }
    private val widget = ScheduleWidget { WidgetGraph(data, FakeLinks) }

    private val personal = listOf("Ірина Коваль", "Олена Демо", "Педикюр", "Манікюр", "11:00", "15:00")

    @Test
    fun afterSignOutTheWidgetShowsNoPersonalData() = runBlocking {
        val signedIn = draw()
        // Positive control: the reader sees list rows too, so the check after sign-out means something.
        for (text in personal) assertTrue("$text before sign-out in $signedIn", signedIn.any { text in it })

        // Sign-out: the session goes and the account's cache is wiped (AccountDataCleaner).
        session.value = null
        calendar.cache.value = emptyMap()
        val signedOut = draw()

        assertTrue("$signedOut", signedOut.any { "Увійдіть" in it })
        for (text in personal) assertTrue("$text after sign-out in $signedOut", signedOut.none { text in it })
    }

    @Test
    fun theSessionAloneDecidesEvenIfACacheWereLeft() = runBlocking {
        // Even if the cache had not been wiped yet, a signed-out widget reads nothing from it.
        session.value = null
        val drawn = draw()

        for (text in personal) assertTrue("$text in $drawn", drawn.none { text in it })
    }

    private suspend fun draw(): List<String> =
        widget.compose(context, size = NailsWidgetTokens.regularSize).texts(context)
}

/**
 * Every text the launcher would show: the views of the RemoteViews and the rows of its lists. The parent must be an
 * AppWidgetHostView, as in a launcher: the platform sets list items only there.
 */
internal fun RemoteViews.texts(context: Context): List<String> {
    val root = apply(context, AppWidgetHostView(context))
    val texts = mutableListOf<String>()
    fun collect(view: View) {
        when (view) {
            is TextView -> view.text?.toString()?.takeIf { it.isNotBlank() }?.let(texts::add)
            is AdapterView<*> -> {
                val adapter = view.adapter ?: return
                for (index in 0 until adapter.count) collect(adapter.getView(index, null, view))
            }
            is ViewGroup -> for (index in 0 until view.childCount) collect(view.getChildAt(index))
        }
    }
    collect(root)
    return texts
}
