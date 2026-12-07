package ua.nails.core.model

import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId

/**
 * GET /calendar for a date range (architecture 7.12, 10.7): what "Сьогодні" and "Тиждень" show.
 * Free windows are not here: the server does not compute them for the calendar.
 */
data class Calendar(
    val from: LocalDate,
    val to: LocalDate,
    val timeZone: ZoneId,
    /** Grows with every change of schedule, rules or appointments of the tenant (architecture 6.5). */
    val calendarVersion: Long,
    val days: List<CalendarDay>,
)

/** One day: every master the user may see, even on a day off (empty [StaffDay.workIntervals]). */
data class CalendarDay(
    val date: LocalDate,
    val staff: List<StaffDay>,
    /**
     * `calendar_version` of the answer this day came with: the day grid compares it with GET /calendar/slots to
     * re-read the older one (plan 1.4.13).
     */
    val calendarVersion: Long = 0,
) {
    /** Appointments of all masters of the day by start time. */
    val appointments: List<CalendarAppointment>
        get() = staff.flatMap { it.appointments }.sortedWith(compareBy({ it.startsAt.toInstant() }, { it.id }))
}

data class StaffDay(
    val staffId: String,
    /** Effective working time without breaks; empty means a day off. */
    val workIntervals: List<TimeSpan>,
    val breaks: List<TimeSpan>,
    /** Appointments that start this day, except cancelled and declined ones. */
    val appointments: List<CalendarAppointment>,
)

data class TimeSpan(val start: OffsetDateTime, val end: OffsetDateTime)

/** Appointment block of the calendar; details (price, phone, notes) come from GET /appointments/{id}. */
data class CalendarAppointment(
    val id: String,
    val staffId: String,
    val status: AppointmentStatus,
    val startsAt: OffsetDateTime,
    val endsAt: OffsetDateTime,
    val bufferBeforeMin: Int,
    val bufferAfterMin: Int,
    val clientName: String?,
    val serviceNames: List<String>,
) {
    /** Where the appointment is relative to [now]: past ones look different from upcoming ones. */
    fun phaseAt(now: Instant): Phase = when {
        !endsAt.toInstant().isAfter(now) -> Phase.Past
        !startsAt.toInstant().isAfter(now) -> Phase.Current
        else -> Phase.Upcoming
    }
}

/** An appointment over, in progress or ahead (the day list and the day grid show them differently). */
enum class Phase { Past, Current, Upcoming }
