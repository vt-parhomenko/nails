package ua.nails.app.navigation

import android.content.Intent
import java.time.LocalDate
import java.time.LocalTime

/**
 * A screen to open from outside the app (architecture 10.3): a push notification (plan 1.4.6), the home screen
 * widget (1.4.11). They start `MainActivity` with these extras; `MainActivity` is `singleTop`, so an open app gets
 * them in `onNewIntent` instead of a second copy of itself. The link is opened on the "Сьогодні" tab, over its root.
 */
sealed interface AppLink {
    data class Appointment(val id: String) : AppLink

    data class Day(val date: LocalDate) : AppLink

    data class Week(val date: LocalDate) : AppLink

    /** A new appointment at [time] of [date] for the master [staffId]: a free seat of the widget's strip (plan 1.4.13). */
    data class Book(val date: LocalDate, val time: LocalTime, val staffId: String) : AppLink

    companion object {
        const val EXTRA_OPEN = "ua.nails.extra.OPEN"
        const val EXTRA_ID = "ua.nails.extra.ID"
        const val EXTRA_DATE = "ua.nails.extra.DATE"
        const val EXTRA_TIME = "ua.nails.extra.TIME"
        const val EXTRA_STAFF = "ua.nails.extra.STAFF"

        const val OPEN_APPOINTMENT = "appointment"
        const val OPEN_DAY = "day"
        const val OPEN_WEEK = "week"
        const val OPEN_BOOK = "book"

        fun fromIntent(intent: Intent?): AppLink? = intent?.let {
            parse(
                open = it.getStringExtra(EXTRA_OPEN),
                id = it.getStringExtra(EXTRA_ID),
                date = it.getStringExtra(EXTRA_DATE),
                time = it.getStringExtra(EXTRA_TIME),
                staff = it.getStringExtra(EXTRA_STAFF),
            )
        }

        /**
         * Anything another app could send is checked: an appointment or master id must look like the server's UUID,
         * a date like `YYYY-MM-DD`, a time like `HH:mm`; otherwise the link is ignored and the app simply opens.
         */
        fun parse(open: String?, id: String?, date: String?, time: String? = null, staff: String? = null): AppLink? = when (open) {
            OPEN_APPOINTMENT -> id?.takeIf { UUID.matches(it) }?.let { Appointment(it.lowercase()) }
            OPEN_DAY -> date?.toDateOrNull()?.let(::Day)
            OPEN_WEEK -> date?.toDateOrNull()?.let(::Week)
            OPEN_BOOK -> {
                val day = date?.toDateOrNull()
                val at = time?.takeIf { TIME.matches(it) }?.let { runCatching { LocalTime.parse(it) }.getOrNull() }
                val master = staff?.takeIf { UUID.matches(it) }?.lowercase()
                if (day != null && at != null && master != null) Book(day, at, master) else null
            }
            else -> null
        }

        private val UUID = Regex("^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$")
        private val TIME = Regex("^([01][0-9]|2[0-3]):[0-5][0-9]$")

        private fun String.toDateOrNull(): LocalDate? = runCatching { LocalDate.parse(this) }.getOrNull()
    }
}
