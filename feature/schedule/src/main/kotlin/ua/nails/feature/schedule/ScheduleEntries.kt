package ua.nails.feature.schedule

import androidx.navigation3.runtime.EntryProviderScope
import androidx.navigation3.runtime.NavKey

/**
 * Screens of the schedule feature for the app's entry provider (architecture 10.3). Plan 1.4.2 adds "Тиждень",
 * appointment details, the appointment form and "Записи" here.
 */
fun EntryProviderScope<NavKey>.scheduleEntries() {
    entry<TodayKey> { TodayRoute() }
}
