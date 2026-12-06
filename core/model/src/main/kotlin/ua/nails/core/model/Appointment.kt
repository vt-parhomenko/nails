package ua.nails.core.model

import java.time.OffsetDateTime

/** Appointment as the master sees it in the schedule (architecture 4.6). */
data class Appointment(
    val id: String,
    val status: AppointmentStatus,
    val startsAt: OffsetDateTime,
    val endsAt: OffsetDateTime,
    val clientName: String?,
    val clientPhone: String?,
    val services: List<String>,
    val totalPrice: Money?,
    val clientComment: String?,
    val staffNote: String?,
)

enum class AppointmentStatus(val apiValue: String) {
    Pending("pending"),
    Confirmed("confirmed"),
    Completed("completed"),
    Cancelled("cancelled"),
    Declined("declined"),
    NoShow("no_show"),

    /** A status this build does not know yet: shown neutrally instead of crashing. */
    Unknown(""),
    ;

    /** Cancelled, declined and no-show appointments no longer occupy the slot. */
    val isInactive: Boolean get() = this == Cancelled || this == Declined || this == NoShow

    companion object {
        fun fromApi(value: String?): AppointmentStatus =
            entries.firstOrNull { it != Unknown && it.apiValue == value } ?: Unknown
    }
}

/** Money in minor units (kopiyky) + ISO 4217 currency, as the API sends it (architecture 7.1). */
data class Money(val amountMinor: Long, val currency: String)
