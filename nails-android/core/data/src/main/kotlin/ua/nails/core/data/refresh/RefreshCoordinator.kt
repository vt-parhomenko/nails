package ua.nails.core.data.refresh

import java.time.LocalDate
import kotlinx.coroutines.flow.Flow

/** Why the open screen should reload (architecture 10.7). Pull-to-refresh is handled by the screen itself. */
enum class RefreshReason {
    /** The app came to the foreground. */
    Foreground,

    /** The device got a network again, or a periodic retry while the server cannot be reached. */
    Reconnected,

    /** A Mercure event, or the realtime stream opened again after a break (`RealtimeSubscription`, plan 1.4.7). */
    Realtime,

    /** An FCM `refresh` data message (plan task 1.4.6). */
    Push,
}

/** What changed: a screen reloads only if its data is affected. */
sealed interface RefreshScope {
    /** Whether the screen showing calendar dates [from]..[to] must reload. */
    fun affectsCalendar(from: LocalDate, to: LocalDate): Boolean

    /** Unknown or everything (foreground, reconnect, FCM `refresh`). */
    data object Everything : RefreshScope {
        override fun affectsCalendar(from: LocalDate, to: LocalDate) = true
    }

    /** `calendar.changed {from, to}`: appointments, schedule or rules of these dates; null bound = open range. */
    data class Calendar(val from: LocalDate?, val to: LocalDate?) : RefreshScope {
        override fun affectsCalendar(from: LocalDate, to: LocalDate): Boolean =
            (this.from == null || !this.from.isAfter(to)) && (this.to == null || !this.to.isBefore(from))
    }

    /** `conversation.message`: inbox screens (stage 2). */
    data object Conversations : RefreshScope {
        override fun affectsCalendar(from: LocalDate, to: LocalDate) = false
    }

    /** `notification.created`: notification feed. */
    data object Notifications : RefreshScope {
        override fun affectsCalendar(from: LocalDate, to: LocalDate) = false
    }
}

data class RefreshSignal(val reason: RefreshReason, val scope: RefreshScope = RefreshScope.Everything)

/**
 * One place that tells the **open** screen to reload (architecture 10.7): the app came to the foreground, the
 * network came back, a Mercure event or an FCM `refresh` arrived. There are no cursors or tombstones: the screen
 * simply re-reads what it shows, so changes and deletions both appear.
 *
 * A screen subscribes to [signals] only while it is visible (between `onStart` and `onStop` of its composable)
 * and reloads itself when it becomes visible again.
 */
interface RefreshCoordinator {
    /** Hot stream without replay. */
    val signals: Flow<RefreshSignal>

    /**
     * A Mercure event as the hub sent it (`type`, JSON `data`); for plan task 1.4.7. Calendar, conversation and
     * notification events become signals; agent events (`turn.*`, `plan.*`) are not refreshes and are ignored here.
     */
    fun onRealtimeEvent(type: String, data: String?)

    /**
     * The realtime stream opened again after a break (plan 1.4.7). The hub keeps no history (architecture 7.7), so
     * whatever changed in the gap is re-read: the open screen reloads everything it shows.
     */
    fun onRealtimeResumed()

    /** FCM data message `type = refresh` (architecture 9.3); for plan task 1.4.6. */
    fun onPushRefresh()
}

/** Process-wide wiring, started once from `Application.onCreate`. */
fun interface DataLayerStartup {
    fun start()
}
