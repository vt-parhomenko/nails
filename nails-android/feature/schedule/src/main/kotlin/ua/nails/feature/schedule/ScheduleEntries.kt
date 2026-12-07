package ua.nails.feature.schedule

import androidx.navigation3.runtime.EntryProviderScope
import androidx.navigation3.runtime.NavKey
import java.time.LocalDate
import ua.nails.core.ui.navigation.AppointmentFormKey
import ua.nails.core.ui.navigation.AppointmentKey

/** Screens of the schedule feature for the app's entry provider (architecture 10.3, 10.4). */
fun EntryProviderScope<NavKey>.scheduleEntries() {
    entry<TodayKey> { TodayRoute() }
    entry<DayKey> { key -> TodayRoute(date = key.date.toLocalDateOrNull()) }
    entry<WeekKey> { key -> WeekRoute(date = key.date.toLocalDateOrNull()) }
    entry<AppointmentsKey> { key -> AppointmentsRoute(filter = key.filter) }
    entry<AppointmentKey> { key -> AppointmentDetailsRoute(appointmentId = key.id) }
    entry<AppointmentFormKey> { key -> AppointmentFormRoute(key) }
}

private fun String.toLocalDateOrNull(): LocalDate? = runCatching { LocalDate.parse(this) }.getOrNull()
