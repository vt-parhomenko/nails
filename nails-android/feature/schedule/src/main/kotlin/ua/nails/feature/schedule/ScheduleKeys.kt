package ua.nails.feature.schedule

import androidx.navigation3.runtime.NavKey
import kotlinx.serialization.Serializable

// Screens of the schedule feature (architecture 10.4). Keys that other features open (details, the form) are in
// `:core:ui` (`ua.nails.core.ui.navigation`). Dates are `YYYY-MM-DD` in the tenant time zone.

/** "Сьогодні": the root of the first tab, the day pager anchored on today. */
@Serializable
data object TodayKey : NavKey

/** A day opened from the week (or a link): the same day pager anchored on [date]. */
@Serializable
data class DayKey(val date: String) : NavKey

/** "Тиждень": seven columns of the week that contains [date]. */
@Serializable
data class WeekKey(val date: String) : NavKey

/** "Записи" with a filter (architecture 10.4). */
@Serializable
data class AppointmentsKey(val filter: AppointmentsFilter = AppointmentsFilter.Upcoming) : NavKey

@Serializable
enum class AppointmentsFilter { Pending, Upcoming, Past, Cancelled }
