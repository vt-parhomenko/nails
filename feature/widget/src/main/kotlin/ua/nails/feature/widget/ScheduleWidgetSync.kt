package ua.nails.feature.widget

import android.content.Context
import androidx.glance.appwidget.GlanceAppWidgetManager
import androidx.glance.appwidget.updateAll
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import dagger.Binds
import dagger.Module
import dagger.hilt.InstallIn
import dagger.hilt.android.qualifiers.ApplicationContext
import dagger.hilt.components.SingletonComponent
import java.time.Clock
import java.time.Duration
import java.time.LocalDate
import java.util.concurrent.atomic.AtomicBoolean
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.FlowPreview
import kotlinx.coroutines.flow.debounce
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.filter
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.merge
import kotlinx.coroutines.launch
import ua.nails.core.data.ApplicationScope
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.calendar.CalendarRepository
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.data.refresh.RefreshReason
import ua.nails.core.data.refresh.RefreshScope
import ua.nails.core.network.ApiResult

/** Redraws placed widgets; Glance on a device, a counter in tests. */
interface ScheduleWidgetUpdater {
    suspend fun hasWidgets(): Boolean

    suspend fun updateAll()
}

/** Background refresh of the widget (WorkManager on a device). */
interface ScheduleWidgetScheduler {
    /** Periodic reload and redraw while widgets are placed (every [ScheduleWidgetWork.PERIOD]). */
    fun keepRefreshing()

    /** One reload as soon as there is a network (the refresh button, a newly placed widget). */
    fun refreshNow()

    fun stop()
}

/**
 * Loads the days the widget shows (today and six more, one GET /calendar) into the calendar cache of the app. The
 * widget redraws from the cache change ([ScheduleWidgetSync]); the worker also redraws explicitly, because "today"
 * and "now" move even when the data does not.
 */
@Singleton
class ScheduleWidgetRefresher @Inject constructor(
    private val sessions: SessionRepository,
    private val calendar: CalendarRepository,
    private val updater: ScheduleWidgetUpdater,
    private val clock: Clock,
) {
    /** Null — nothing to load: signed out, or the change does not touch the widget's days. */
    suspend fun refresh(scope: RefreshScope = RefreshScope.Everything): ApiResult<Unit>? {
        val session = sessions.session.first() ?: return null
        val today = LocalDate.now(clock.withZone(session.timeZone))
        val last = today.plusDays(WIDGET_DAYS - 1)
        if (!scope.affectsCalendar(today, last)) return null
        return calendar.refresh(today, last)
    }

    /** The periodic and the one-off work: reload, then redraw whatever came of it (a failure keeps the cache). */
    suspend fun refreshAndRedraw() {
        refresh()
        updater.updateAll()
    }
}

/**
 * Keeps placed widgets in step with the app (plan 1.4.11), started once from `Application.onCreate`:
 * - redraws them whenever what they show changes — the app synced the calendar cache (any screen, realtime, the
 *   worker), sign-out or a 401 (the data must leave the widget at once), another color scheme or mode;
 * - reloads the widget's days on `calendar.changed` from realtime and on FCM `refresh` (plan 1.4.6), even when the
 *   open screen is not a calendar one, and right after a sign-in;
 * - makes sure the periodic refresh is scheduled while widgets exist (after an app update too).
 * Nothing runs for the widget while none is placed.
 */
@Singleton
class ScheduleWidgetSync @Inject constructor(
    private val sessions: SessionRepository,
    private val data: ScheduleWidgetData,
    private val refreshes: RefreshCoordinator,
    private val refresher: ScheduleWidgetRefresher,
    private val updater: ScheduleWidgetUpdater,
    private val scheduler: ScheduleWidgetScheduler,
    @ApplicationScope private val scope: CoroutineScope,
) {
    private val started = AtomicBoolean(false)

    @OptIn(FlowPreview::class)
    fun start() {
        if (!started.compareAndSet(false, true)) return
        scope.launch {
            if (updater.hasWidgets()) scheduler.keepRefreshing()
        }
        scope.launch {
            data.inputs()
                .distinctUntilChanged()
                // One redraw for a burst (sign-out clears the cache and the session one after another).
                .debounce(REDRAW_DEBOUNCE_MS)
                .collect { if (updater.hasWidgets()) updater.updateAll() }
        }
        scope.launch {
            val calendarEvents = refreshes.signals
                .filter { it.reason == RefreshReason.Realtime || it.reason == RefreshReason.Push }
                .map { it.scope }
            // The first value is the session the process started with, not a new sign-in.
            val signIns = sessions.session.map { it?.key }.distinctUntilChanged().drop(1).filterNotNull()
                .map { RefreshScope.Everything }
            merge(calendarEvents, signIns).collect { changed ->
                if (updater.hasWidgets()) refresher.refresh(changed)
            }
        }
    }

    internal companion object {
        const val REDRAW_DEBOUNCE_MS = 300L
    }
}

internal class GlanceScheduleWidgetUpdater @Inject constructor(
    @ApplicationContext private val context: Context,
) : ScheduleWidgetUpdater {
    override suspend fun hasWidgets(): Boolean =
        GlanceAppWidgetManager(context).getGlanceIds(ScheduleWidget::class.java).isNotEmpty()

    override suspend fun updateAll() = ScheduleWidget().updateAll(context)
}

class WorkManagerScheduleWidgetScheduler @Inject constructor(
    @ApplicationContext private val context: Context,
) : ScheduleWidgetScheduler {
    private val work get() = WorkManager.getInstance(context)

    private val withNetwork = Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()

    /**
     * No network constraint: without a network the run still redraws (a new day, free time that has passed) and the
     * reload simply fails, keeping the cache.
     */
    override fun keepRefreshing() {
        work.enqueueUniquePeriodicWork(
            ScheduleWidgetWork.PERIODIC,
            ExistingPeriodicWorkPolicy.KEEP,
            PeriodicWorkRequestBuilder<ScheduleWidgetWorker>(ScheduleWidgetWork.PERIOD).build(),
        )
    }

    override fun refreshNow() {
        work.enqueueUniqueWork(
            ScheduleWidgetWork.NOW,
            ExistingWorkPolicy.KEEP,
            OneTimeWorkRequestBuilder<ScheduleWidgetWorker>().setConstraints(withNetwork).build(),
        )
    }

    override fun stop() {
        work.cancelUniqueWork(ScheduleWidgetWork.PERIODIC)
        work.cancelUniqueWork(ScheduleWidgetWork.NOW)
    }
}

object ScheduleWidgetWork {
    const val PERIODIC = "schedule-widget-refresh"
    const val NOW = "schedule-widget-refresh-now"

    /**
     * How often placed widgets reload their days without the app. Push (plan 1.4.6) will bring new appointments at
     * once; until then this is how a booking reaches the widget with the app closed.
     */
    val PERIOD: Duration = Duration.ofMinutes(30)
}

/** Reloads and redraws the widget in the background; created by WorkManager, reaches the app graph via Hilt. */
class ScheduleWidgetWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        applicationContext.widgetEntryPoint().refresher().refreshAndRedraw()
        return Result.success()
    }
}

@Module
@InstallIn(SingletonComponent::class)
internal interface ScheduleWidgetBindings {
    @Binds
    fun data(impl: RepositoryWidgetData): ScheduleWidgetData

    @Binds
    fun updater(impl: GlanceScheduleWidgetUpdater): ScheduleWidgetUpdater

    @Binds
    fun scheduler(impl: WorkManagerScheduleWidgetScheduler): ScheduleWidgetScheduler
}
