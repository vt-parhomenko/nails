package ua.nails.core.model

import java.time.OffsetDateTime

/**
 * Appointment as the master sees it in "Записи" and in the details (GET /appointments, GET /appointments/{id};
 * architecture 4.6, 7.12, 7.19). The day and week views read the lighter [CalendarAppointment] from the cache.
 */
data class Appointment(
    val id: String,
    val status: AppointmentStatus,
    val startsAt: OffsetDateTime,
    val endsAt: OffsetDateTime,
    val clientName: String?,
    val clientPhone: String?,
    /** Positions in order: the main service or combo first, then add-ons (a snapshot at booking time). */
    val items: List<AppointmentItem>,
    val totalPrice: Money?,
    val clientComment: String?,
    val staffNote: String?,
    val staffId: String? = null,
    val clientId: String? = null,
    val source: AppointmentSource = AppointmentSource.Unknown,
    /** Label of the link the client came from: `qr`, `link`, `ig`, `tg` (architecture 10.10). */
    val referralSrc: String? = null,
    val totalDurationMin: Int? = null,
    /** What the client actually paid for a completed appointment. */
    val finalPrice: Money? = null,
    /** Booked by the master outside the working hours, with an explicit confirmation. */
    val outsideHours: Boolean = false,
    val confirmedAt: OffsetDateTime? = null,
    val cancelledAt: OffsetDateTime? = null,
    /** Actor of the cancellation (`staff`, `client_web`, `master_agent`…, architecture 1.4). */
    val cancelledBy: String? = null,
    /** `client_cancelled`, `master_unavailable`, `other`, `undo`. */
    val cancelReason: String? = null,
    /** For `If-Match` of PATCH and actions (architecture 7.1). */
    val version: Long? = null,
) {
    /** Service names in order, for lists. */
    val services: List<String> get() = items.map { it.name }

    /** Main service or combo of the appointment (the first position), if any. */
    val mainItem: AppointmentItem? get() = items.firstOrNull { it.kind != ServiceKind.Addon }
}

data class AppointmentItem(
    val serviceId: String?,
    val name: String,
    val kind: ServiceKind,
    val durationMin: Int?,
    val price: Money?,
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

    /** Pending and confirmed appointments occupy the master's time (the server's EXCLUDE, architecture 4.6). */
    val occupiesTime: Boolean get() = this == Pending || this == Confirmed

    companion object {
        fun fromApi(value: String?): AppointmentStatus =
            entries.firstOrNull { it != Unknown && it.apiValue == value } ?: Unknown
    }
}

/** Where an appointment came from (`appointments.source`, architecture 4.6). */
enum class AppointmentSource(val apiValue: String) {
    Web("web"),
    TelegramMiniApp("telegram_mini_app"),
    TelegramChat("telegram_chat"),
    Viber("viber"),
    Instagram("instagram"),
    StaffApp("staff_app"),
    StaffVoice("staff_voice"),
    WebAdmin("web_admin"),
    Unknown(""),
    ;

    companion object {
        fun fromApi(value: String?): AppointmentSource =
            entries.firstOrNull { it != Unknown && it.apiValue == value } ?: Unknown
    }
}

/** Reasons of `POST /appointments/{id}/cancel` the master can choose (architecture 7.19). */
enum class CancelReason(val apiValue: String) {
    ClientCancelled("client_cancelled"),
    MasterUnavailable("master_unavailable"),
    Other("other"),
}

/** Money in minor units (kopiyky) + ISO 4217 currency, as the API sends it (architecture 7.1). */
data class Money(val amountMinor: Long, val currency: String)
