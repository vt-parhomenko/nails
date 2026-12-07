package ua.nails.core.ui.navigation

import androidx.navigation3.runtime.NavKey
import kotlinx.serialization.Serializable

// Screens of :feature:services and :feature:rules that «Ще» (:feature:settings) opens (architecture 10.3, 10.4);
// later the agent's cards too (milestone 1.6).

/** «Послуги»: the services of the tenant by category; the form of a service from there. */
@Serializable
data object ServicesKey : NavKey

/** «Графік роботи»: the weekly template and exceptions of a master (the studio owner picks the master there). */
@Serializable
data object WorkScheduleKey : NavKey

/** «Правила запису»: general booking rules and periods with other rules. */
@Serializable
data object BookingRulesKey : NavKey
