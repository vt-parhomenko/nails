package ua.nails.feature.schedule

import java.time.Instant
import java.time.OffsetDateTime
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.TimeSpan
import ua.nails.core.model.freeTime

/** Where an appointment is relative to now: past ones look different from upcoming ones (device review of 1.4.1). */
enum class Phase { Past, Current, Upcoming }

/** One row of the day timeline (architecture 10.4): appointments, breaks, free time and the "now" line. */
sealed interface TimelineItem {
    val key: String

    data class Booked(val appointment: CalendarAppointment, val phase: Phase) : TimelineItem {
        override val key: String get() = "a:${appointment.id}"
    }

    data class Break(val start: OffsetDateTime, val end: OffsetDateTime) : TimelineItem {
        override val key: String get() = "b:$start"
    }

    /** Free working time of [staffId]; a tap books it (the form gets the date, start and master). */
    data class Free(val start: OffsetDateTime, val end: OffsetDateTime, val staffId: String) : TimelineItem {
        override val key: String get() = "f:$staffId:$start"
    }

    data class Now(val at: Instant) : TimelineItem {
        override val key: String get() = "now"
    }
}

/**
 * The day as the master reads it. With one master shown (solo, a studio master, or the owner's chip of one master)
 * there are working hours, breaks and free time; with all masters of a studio only appointments, each with a name.
 */
data class DayTimeline(
    val items: List<TimelineItem>,
    /** Working time of the one shown master without breaks; null when several masters are shown. */
    val workingHours: List<TimeSpan>?,
) {
    val appointments: List<CalendarAppointment> get() = items.filterIsInstance<TimelineItem.Booked>().map { it.appointment }

    /** One master shown and no working time that day. */
    val isDayOff: Boolean get() = workingHours?.isEmpty() == true

    /** Nothing to do or book that day: no appointments and no free time (breaks alone are not worth a list). */
    val isEmpty: Boolean get() = items.none { it is TimelineItem.Booked || it is TimelineItem.Free }
}

/**
 * Builds the timeline of [day] for [staffId] (null — every master in the day). Free time is [freeTime] of the one
 * shown master (the widget of plan 1.4.11 shows the same); exact windows for a service come from GET /availability
 * in the form. The "now" line is drawn only for [isToday].
 */
fun buildTimeline(day: CalendarDay, staffId: String?, now: Instant, isToday: Boolean): DayTimeline {
    val shown = if (staffId == null) day.staff else day.staff.filter { it.staffId == staffId }
    val appointments = shown.flatMap { it.appointments }.sortedWith(compareBy({ it.startsAt.toInstant() }, { it.id }))
    val single = shown.singleOrNull()

    val rows = mutableListOf<Pair<Instant, TimelineItem>>()
    appointments.forEach { rows += it.startsAt.toInstant() to TimelineItem.Booked(it, it.phaseAt(now)) }
    if (single != null) {
        single.breaks.forEach { rows += it.start.toInstant() to TimelineItem.Break(it.start, it.end) }
        single.freeTime(now).forEach { (start, end) ->
            rows += start.toInstant() to TimelineItem.Free(start, end, single.staffId)
        }
    }
    rows.sortBy { it.first }
    val items = rows.map { it.second }.toMutableList()
    if (isToday && items.isNotEmpty()) {
        // After everything that has started: an appointment in progress stays above the line.
        val index = rows.indexOfFirst { (start, item) -> start.isAfter(now) || item is TimelineItem.Free && !start.isBefore(now) }
        items.add(if (index < 0) items.size else index, TimelineItem.Now(now))
    }
    return DayTimeline(items = items, workingHours = single?.workIntervals)
}

private fun CalendarAppointment.phaseAt(now: Instant): Phase = when {
    !endsAt.toInstant().isAfter(now) -> Phase.Past
    !startsAt.toInstant().isAfter(now) -> Phase.Current
    else -> Phase.Upcoming
}
