package ua.nails.app.navigation

import android.content.Intent
import java.time.LocalDate

/**
 * A screen to open from outside the app (architecture 10.3): a push notification (plan 1.4.6), the home screen
 * widget (1.4.11). They start `MainActivity` with these extras; `MainActivity` is `singleTop`, so an open app gets
 * them in `onNewIntent` instead of a second copy of itself. The link is opened on the "Сьогодні" tab, over its root.
 */
sealed interface AppLink {
    data class Appointment(val id: String) : AppLink

    data class Day(val date: LocalDate) : AppLink

    data class Week(val date: LocalDate) : AppLink

    companion object {
        const val EXTRA_OPEN = "ua.nails.extra.OPEN"
        const val EXTRA_ID = "ua.nails.extra.ID"
        const val EXTRA_DATE = "ua.nails.extra.DATE"

        const val OPEN_APPOINTMENT = "appointment"
        const val OPEN_DAY = "day"
        const val OPEN_WEEK = "week"

        fun fromIntent(intent: Intent?): AppLink? = intent?.let {
            parse(it.getStringExtra(EXTRA_OPEN), it.getStringExtra(EXTRA_ID), it.getStringExtra(EXTRA_DATE))
        }

        /**
         * Anything another app could send is checked: an appointment id must look like the server's UUID, a date
         * like `YYYY-MM-DD`; otherwise the link is ignored and the app simply opens.
         */
        fun parse(open: String?, id: String?, date: String?): AppLink? = when (open) {
            OPEN_APPOINTMENT -> id?.takeIf { UUID.matches(it) }?.let { Appointment(it.lowercase()) }
            OPEN_DAY -> date?.toDateOrNull()?.let(::Day)
            OPEN_WEEK -> date?.toDateOrNull()?.let(::Week)
            else -> null
        }

        private val UUID = Regex("^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$")

        private fun String.toDateOrNull(): LocalDate? = runCatching { LocalDate.parse(this) }.getOrNull()
    }
}
