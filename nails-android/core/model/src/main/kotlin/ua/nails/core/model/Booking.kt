package ua.nails.core.model

import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId

/** Kind of a service (architecture 4.3): main, add-on to a main one, or a combo of the master's services. */
enum class ServiceKind(val apiValue: String) {
    Main("main"),
    Addon("addon"),
    Combo("combo"),
    ;

    companion object {
        /** Unknown kinds are treated as main: they still can be booked and shown. */
        fun fromApi(value: String?): ServiceKind = entries.firstOrNull { it.apiValue == value } ?: Main
    }
}

/**
 * A service of the tenant (ServiceResource of GET /services, architecture 4.3, 7.16): the same shape for a service
 * from the standard catalog and the master's own one.
 */
data class Service(
    val id: String,
    val kind: ServiceKind,
    val name: String,
    val durationMin: Int,
    val price: Money,
    val priceIsFrom: Boolean,
    val isActive: Boolean,
    val position: Int,
    /** Add-ons the client may take with this service, in order. */
    val addonIds: List<String>,
    val description: String? = null,
    /** Item of the standard catalog; null — the master's own service. */
    val catalogServiceId: String? = null,
    /** Catalog category; null — the group «Інше». */
    val catalogCategoryId: String? = null,
    /** Break before / after the service in minutes; null — from the booking rules. */
    val bufferBeforeMin: Int? = null,
    val bufferAfterMin: Int? = null,
    /** Clients may book it themselves (booking page, Telegram). */
    val isBookableOnline: Boolean = true,
    /** Parts of a combo, in order; empty for other kinds. */
    val comboItemIds: List<String> = emptyList(),
    /** Everyday names for the voice agent («манік», «гелька»), lower case. */
    val aliases: List<String> = emptyList(),
    /** For `If-Match` of PATCH /services/{id}. */
    val version: Long = 0,
)

/** A client in search results of the appointment form (GET /clients?q=, architecture 7.20). */
data class ClientSummary(
    val id: String,
    val displayName: String,
    val phone: String?,
    val isBlocked: Boolean,
    val visitsCount: Int,
)

/**
 * Free windows for the master (GET /availability, audience STAFF, architecture 6.8): the whole grid; [Slot.recommended]
 * marks the windows clients see too (compaction), shown with a star.
 */
data class StaffAvailability(
    val serviceId: String,
    val staffId: String?,
    val timeZone: ZoneId,
    /** Masters who do the choice, with their duration and price. */
    val offers: List<StaffOffer>,
    val days: List<AvailabilityDay>,
)

data class StaffOffer(val staffId: String, val durationMin: Int, val price: Money)

data class AvailabilityDay(val date: LocalDate, val slots: List<Slot>)

/** [staffIds] — who can take it, in assignment order; [end] is by the first master's duration. */
data class Slot(
    val start: OffsetDateTime,
    val end: OffsetDateTime,
    val recommended: Boolean,
    val staffIds: List<String>,
)

/** A free window the server offers instead of a taken one (409 `slot_taken`, architecture 7.13, 7.19). */
data class SlotAlternative(val start: OffsetDateTime, val end: OffsetDateTime, val staffId: String?)

/** Client of a new appointment: an existing one or a new one with a name and maybe a phone (architecture 7.19). */
sealed interface ClientChoice {
    data class Existing(val id: String, val name: String, val phone: String?) : ClientChoice
    data class New(val name: String, val phone: String?) : ClientChoice
}

/** POST /appointments by the master (architecture 7.19). [staffId] null — the user themselves. */
data class NewAppointment(
    val client: ClientChoice,
    val serviceId: String,
    val addonIds: List<String>,
    val staffId: String?,
    val start: OffsetDateTime,
    val outsideHours: Boolean,
    val notifyClient: Boolean,
    val staffNote: String?,
)

/**
 * POST /appointments/{id}/reschedule (architecture 7.19): new time; another master (owner only) and another choice
 * of services only when given.
 */
data class Reschedule(
    val start: OffsetDateTime,
    val staffId: String?,
    val serviceId: String?,
    val addonIds: List<String>,
    val outsideHours: Boolean,
    val notifyClient: Boolean,
)

/** Status actions of the appointment details (POST /appointments/{id}/…, architecture 4.6, 7.19). */
sealed interface AppointmentAction {
    /** `pending` → `confirmed`. */
    data class Confirm(val notifyClient: Boolean) : AppointmentAction

    /** `pending` → `declined`. */
    data class Decline(val notifyClient: Boolean) : AppointmentAction

    /** `pending`, `confirmed` → `cancelled`. */
    data class Cancel(val reason: CancelReason, val notifyClient: Boolean) : AppointmentAction

    /** `confirmed` → `completed`, only after the start; null [finalPriceMinor] — the appointment's total. */
    data class Complete(val finalPriceMinor: Long?) : AppointmentAction

    /** `confirmed` → `no_show`, only after the start. */
    data object NoShow : AppointmentAction
}
