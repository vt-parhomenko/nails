package ua.nails.core.model

import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId

/**
 * GET /calendar/slots (architecture 7.24): the free slots of every master the user may see, with whether the booking
 * page offers each of them right now. Live state, never cached on the device: "open for clients" depends on the
 * moment ([asOf]). The day grid (plan 1.4.13) merges it with the cached calendar by (date, staff).
 */
data class CalendarSlots(
    val from: LocalDate,
    val to: LocalDate,
    val timeZone: ZoneId,
    /** The same counter as in GET /calendar: a different one means one of the two answers is older. */
    val calendarVersion: Long,
    /** The moment "past" and the minimum lead time were computed for. */
    val asOf: OffsetDateTime,
    /** The service of the request; null — every master has a reference service of their own. */
    val serviceId: String?,
    val addonIds: List<String>,
    val staff: List<StaffSlots>,
) {
    fun staff(staffId: String): StaffSlots? = staff.firstOrNull { it.staffId == staffId }

    fun day(staffId: String, date: LocalDate): StaffSlotDay? = staff(staffId)?.days?.firstOrNull { it.date == date }
}

data class StaffSlots(
    val staffId: String,
    val onlineBooking: OnlineBooking,
    /** The service the slots were computed for (the master's own duration); null — nothing to compute, no slots. */
    val service: SlotService?,
    val days: List<StaffSlotDay>,
)

data class SlotService(val id: String, val name: String, val durationMin: Int)

/** [stepMin] — the grid step of the date: the rules' step or the service with its buffers back to back. */
data class StaffSlotDay(
    val date: LocalDate,
    val stepMin: Int?,
    /** By start; they may overlap (a step shorter than the service, a slot right up to the next appointment). */
    val slots: List<FreeSlot>,
)

/** A moment a client could start the reference service; [notOfferedReason] is null when [offered]. */
data class FreeSlot(
    val start: OffsetDateTime,
    val end: OffsetDateTime,
    val offered: Boolean,
    val notOfferedReason: NotOfferedReason?,
)

/** Whether clients can book this master online for the reference service at all (architecture 7.24). */
enum class OnlineBooking(val apiValue: String) {
    Enabled("enabled"),

    /** The booking page of the tenant is not ready: no booking rules or no published consent text. */
    BookingPageUnavailable("booking_page_unavailable"),

    /** Online booking of the master is off, or the master does not work any more. */
    StaffDisabled("staff_disabled"),

    /** The reference service cannot be booked online (or the master does not do it). */
    ServiceNotOnline("service_not_online"),

    /** A value this build does not know: treated as "not enabled". */
    Unknown(""),
    ;

    companion object {
        fun fromApi(value: String?): OnlineBooking = entries.firstOrNull { it.apiValue.isNotEmpty() && it.apiValue == value } ?: Unknown
    }
}

/** Why a free slot is not offered to clients now: only the first by priority, in this order (architecture 7.24). */
enum class NotOfferedReason(val apiValue: String) {
    Past("past"),
    OnlineBookingOff("online_booking_off"),
    BeyondHorizon("beyond_horizon"),
    MinLead("min_lead"),
    Compaction("compaction"),

    /** A reason this build does not know: shown as a neutral "not open yet". */
    Unknown(""),
    ;

    companion object {
        fun fromApi(value: String?): NotOfferedReason? = when {
            value == null -> null
            else -> entries.firstOrNull { it.apiValue.isNotEmpty() && it.apiValue == value } ?: Unknown
        }
    }
}
