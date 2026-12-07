package ua.nails.feature.widget

import android.content.Context
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.datastore.preferences.core.stringPreferencesKey
import androidx.glance.GlanceId
import androidx.glance.GlanceTheme
import androidx.glance.action.ActionParameters
import androidx.glance.appwidget.GlanceAppWidget
import androidx.glance.appwidget.GlanceAppWidgetReceiver
import androidx.glance.appwidget.SizeMode
import androidx.glance.appwidget.action.ActionCallback
import androidx.glance.appwidget.provideContent
import androidx.glance.appwidget.state.updateAppWidgetState
import androidx.glance.currentState
import java.time.LocalDate
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.flatMapLatest
import kotlinx.coroutines.flow.flowOf
import ua.nails.core.designsystem.theme.NailsWidgetTokens
import ua.nails.core.model.Appearance
import ua.nails.core.model.Cached
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.Session

/**
 * Home screen widget of the schedule (ТЗ «Віджет на робочий стіл», plan 1.4.11): «Сьогодні», «Завтра» and «Тиждень»
 * switched right in the widget, from the calendar cache of the app, in the app's color scheme. Glance renders it on
 * demand: [ScheduleWidgetSync] asks for a redraw whenever the cache, the sign-in or the appearance changes.
 */
class ScheduleWidget internal constructor(private val graph: (Context) -> WidgetGraph) : GlanceAppWidget() {
    constructor() : this(::appWidgetGraph)

    override val sizeMode: SizeMode = SizeMode.Responsive(
        setOf(NailsWidgetTokens.compactSize, NailsWidgetTokens.regularSize, NailsWidgetTokens.wideSize, NailsWidgetTokens.widestSize),
    )

    override suspend fun provideGlance(context: Context, id: GlanceId) {
        val (source, links) = graph(context).let { it.data to it.links }
        val inputs = source.inputs()
        // Read once before composing, so the first frame already has the data instead of an empty widget.
        val initial = inputs.first()
        provideContent {
            val mode = ScheduleWidgetMode.fromKey(currentState(MODE_KEY))
            val current by inputs.collectAsState(initial)
            val state = scheduleWidgetState(current.session, mode, current.days, source.clock.instant(), current.slots)
            GlanceTheme(colors = widgetColors(current.appearance)) {
                ScheduleWidgetContent(state, links, tilePalette(current.appearance))
            }
        }
    }
}

/** Everything the content depends on; equal inputs draw the same widget. */
internal data class WidgetInputs(
    val session: Session?,
    val appearance: Appearance,
    val days: Map<LocalDate, Cached<CalendarDay>>,
    val slots: Map<LocalDate, CalendarSlots> = emptyMap(),
)

/**
 * Signed out — no cache is read at all; signed in — the cached days the widget shows ([WIDGET_DAYS] from today) and
 * the kept free slots of those days (the strip of the day, plan 1.4.13).
 */
@OptIn(ExperimentalCoroutinesApi::class)
internal fun ScheduleWidgetData.inputs(): Flow<WidgetInputs> =
    combine(session, appearance) { session, appearance -> session to appearance }
        .flatMapLatest { (session, appearance) ->
            if (session == null) {
                flowOf(WidgetInputs(null, appearance, emptyMap()))
            } else {
                val today = LocalDate.now(clock.withZone(session.timeZone))
                val last = today.plusDays(WIDGET_DAYS - 1)
                combine(cachedDays(today, last), cachedSlots(today, last)) { days, slots -> WidgetInputs(session, appearance, days, slots) }
            }
        }

class ScheduleWidgetReceiver : GlanceAppWidgetReceiver() {
    override val glanceAppWidget: GlanceAppWidget = ScheduleWidget()

    /** The first widget is placed: load the days it shows now and keep them fresh in the background. */
    override fun onEnabled(context: Context) {
        super.onEnabled(context)
        val work = WorkManagerScheduleWidgetScheduler(context)
        work.keepRefreshing()
        work.refreshNow()
    }

    /** The last widget is removed: no background refresh for nobody. */
    override fun onDisabled(context: Context) {
        super.onDisabled(context)
        WorkManagerScheduleWidgetScheduler(context).stop()
    }
}

/** The only value stored per widget: its mode. No personal data is kept in the widget's own state. */
internal val MODE_KEY = stringPreferencesKey("mode")

internal val MODE_PARAMETER = ActionParameters.Key<String>("mode")

/** A mode tab was tapped: remember the mode for this widget and redraw it. Glance creates callbacks by reflection. */
class SelectScheduleWidgetMode : ActionCallback {
    override suspend fun onAction(context: Context, glanceId: GlanceId, parameters: ActionParameters) {
        val mode = ScheduleWidgetMode.fromKey(parameters[MODE_PARAMETER])
        updateAppWidgetState(context, glanceId) { it[MODE_KEY] = mode.key }
        ScheduleWidget().update(context, glanceId)
    }
}

/** The refresh button: reload the shown days now (the cache change redraws every widget). */
class RefreshScheduleWidget : ActionCallback {
    override suspend fun onAction(context: Context, glanceId: GlanceId, parameters: ActionParameters) {
        WorkManagerScheduleWidgetScheduler(context).refreshNow()
    }
}
