package ua.nails.feature.rules

import androidx.navigation3.runtime.EntryProviderScope
import androidx.navigation3.runtime.NavKey
import kotlinx.serialization.Serializable
import ua.nails.core.ui.navigation.BookingRulesKey
import ua.nails.core.ui.navigation.WorkScheduleKey

// Screens of the rules feature (architecture 10.4). The roots «Графік роботи» and «Правила запису», which «Ще» opens,
// are `WorkScheduleKey` and `BookingRulesKey` in `:core:ui`.

/** The weekly template of [staffId], starting from the version [templateId] (null — the one in force today). */
@Serializable
data class WeeklyTemplateKey(val staffId: String, val templateId: String? = null) : NavKey

/** A new exception of [staffId] or the edit of [exceptionId]. */
@Serializable
data class ScheduleExceptionKey(val staffId: String, val exceptionId: String? = null) : NavKey

/** A new period with other booking rules or the edit of [periodId]. */
@Serializable
data class BookingRulesPeriodKey(val periodId: String? = null) : NavKey

/** Screens of the rules feature for the app's entry provider (architecture 10.3, 10.4). */
fun EntryProviderScope<NavKey>.rulesEntries() {
    entry<WorkScheduleKey> { WorkScheduleRoute() }
    entry<WeeklyTemplateKey> { key -> WeeklyTemplateRoute(key) }
    entry<ScheduleExceptionKey> { key -> ScheduleExceptionRoute(key) }
    entry<BookingRulesKey> { BookingRulesRoute() }
    entry<BookingRulesPeriodKey> { key -> BookingRulesPeriodRoute(key) }
}
