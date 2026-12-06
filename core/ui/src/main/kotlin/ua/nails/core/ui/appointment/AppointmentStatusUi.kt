package ua.nails.core.ui.appointment

import androidx.annotation.StringRes
import androidx.compose.material3.MaterialTheme
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.ui.R

// Appointment status as every list shows it: the day, "Записи", the details and a client's history.

/** Status label of an appointment; confirmed (the usual state) has none in lists. */
@StringRes
fun AppointmentStatus.labelRes(): Int? = when (this) {
    AppointmentStatus.Pending -> R.string.appointment_status_pending
    AppointmentStatus.Completed -> R.string.appointment_status_completed
    AppointmentStatus.Cancelled -> R.string.appointment_status_cancelled
    AppointmentStatus.Declined -> R.string.appointment_status_declined
    AppointmentStatus.NoShow -> R.string.appointment_status_no_show
    AppointmentStatus.Confirmed, AppointmentStatus.Unknown -> null
}

/** Status in the details, confirmed included. */
@StringRes
fun AppointmentStatus.fullLabelRes(): Int = labelRes() ?: when (this) {
    AppointmentStatus.Confirmed -> R.string.appointment_status_confirmed
    else -> R.string.appointment_status_unknown
}

@Composable
fun AppointmentStatus.labelColor(): Color = when (this) {
    AppointmentStatus.Pending -> MaterialTheme.colorScheme.tertiary
    AppointmentStatus.Cancelled, AppointmentStatus.Declined, AppointmentStatus.NoShow -> MaterialTheme.colorScheme.error
    else -> MaterialTheme.colorScheme.onSurfaceVariant
}
