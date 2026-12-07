package ua.nails.core.ui.navigation

import androidx.navigation3.runtime.NavKey
import kotlinx.serialization.Serializable

// Screens of :feature:schedule that other features open too (architecture 10.3): appointment details from a
// client's history (1.4.3), push and the widget (1.4.6, 1.4.11, through `:app`), a new appointment from a client
// card. Dates are `YYYY-MM-DD`, times `HH:mm` in the tenant time zone.

/** Appointment details with every action (architecture 10.4). */
@Serializable
data class AppointmentKey(val id: String) : NavKey

/**
 * New appointment, or a new time / master / services of an existing one ([appointmentId]). The rest prefills the
 * form: the free time tapped in the day, the master of that day, a client from the client card; a free time of the
 * assistant's answer brings its service with add-ons too ([serviceId], [addonIds], plan 1.6.3).
 */
@Serializable
data class AppointmentFormKey(
    val appointmentId: String? = null,
    val date: String? = null,
    val time: String? = null,
    val staffId: String? = null,
    val clientId: String? = null,
    val clientName: String? = null,
    val serviceId: String? = null,
    val addonIds: List<String> = emptyList(),
) : NavKey
