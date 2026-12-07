package ua.nails.feature.widget

import android.content.Context
import android.content.Intent
import dagger.hilt.EntryPoint
import dagger.hilt.InstallIn
import dagger.hilt.android.EntryPointAccessors
import dagger.hilt.components.SingletonComponent
import java.time.Clock
import java.time.LocalDate
import java.time.LocalTime
import javax.inject.Inject
import kotlinx.coroutines.flow.Flow
import ua.nails.core.data.AppearanceRepository
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.calendar.CalendarRepository
import ua.nails.core.data.calendar.CalendarSlotsRepository
import ua.nails.core.model.Appearance
import ua.nails.core.model.Cached
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.Session

/**
 * Screens of the app the widget opens (architecture 10.3): `:app` builds the intents for `MainActivity` with its
 * `AppLink` extras, so this module does not know the activity.
 */
interface ScheduleWidgetLinks {
    /** The app as the launcher opens it (sign-in when signed out). */
    fun app(context: Context): Intent

    fun appointment(context: Context, id: String): Intent

    fun day(context: Context, date: LocalDate): Intent

    fun week(context: Context, date: LocalDate): Intent

    /** A new appointment at [time] of [date] for [staffId]: a free seat of the strip of the day (plan 1.4.13). */
    fun book(context: Context, date: LocalDate, time: LocalTime, staffId: String): Intent
}

/** What the widget reads: the app's data layer on a device, fakes in tests. */
interface ScheduleWidgetData {
    val session: Flow<Session?>
    val appearance: Flow<Appearance>
    val clock: Clock

    fun cachedDays(from: LocalDate, to: LocalDate): Flow<Map<LocalDate, Cached<CalendarDay>>>

    /** The kept GET /calendar/slots of the reference services, one per date (plan 1.4.13). */
    fun cachedSlots(from: LocalDate, to: LocalDate): Flow<Map<LocalDate, CalendarSlots>>
}

internal class RepositoryWidgetData @Inject constructor(
    sessions: SessionRepository,
    appearances: AppearanceRepository,
    private val calendar: CalendarRepository,
    private val slots: CalendarSlotsRepository,
    override val clock: Clock,
) : ScheduleWidgetData {
    override val session: Flow<Session?> = sessions.session
    override val appearance: Flow<Appearance> = appearances.appearance

    override fun cachedDays(from: LocalDate, to: LocalDate) = calendar.observeCached(from, to)

    override fun cachedSlots(from: LocalDate, to: LocalDate) = slots.observeCached(from, to)
}

/** What a drawn widget needs: the data and the links of its taps. */
internal class WidgetGraph(val data: ScheduleWidgetData, val links: ScheduleWidgetLinks)

/**
 * Glance creates the widget, its receiver, the action callbacks and WorkManager the worker, not Hilt: they reach
 * the app graph through this entry point.
 */
@EntryPoint
@InstallIn(SingletonComponent::class)
interface ScheduleWidgetEntryPoint {
    fun widgetData(): ScheduleWidgetData

    fun links(): ScheduleWidgetLinks

    fun refresher(): ScheduleWidgetRefresher
}

internal fun Context.widgetEntryPoint(): ScheduleWidgetEntryPoint =
    EntryPointAccessors.fromApplication(applicationContext, ScheduleWidgetEntryPoint::class.java)

internal fun appWidgetGraph(context: Context): WidgetGraph =
    context.widgetEntryPoint().let { WidgetGraph(it.widgetData(), it.links()) }
