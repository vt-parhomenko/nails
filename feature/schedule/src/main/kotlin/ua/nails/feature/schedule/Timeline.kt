package ua.nails.feature.schedule

import java.time.Duration
import java.time.Instant
import java.time.OffsetDateTime
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.TimeSpan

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
 * Builds the timeline of [day] for [staffId] (null — every master in the day). Free time is the working time minus
 * appointments with their buffers, only from now on (rounded up to [FREE_STEP]) and at least [MIN_FREE] long: the
 * calendar does not compute free windows (architecture 7.12), and exact windows for a service come from
 * GET /availability in the form. The "now" line is drawn only for [isToday].
 */
fun buildTimeline(day: CalendarDay, staffId: String?, now: Instant, isToday: Boolean): DayTimeline {
    val shown = if (staffId == null) day.staff else day.staff.filter { it.staffId == staffId }
    val appointments = shown.flatMap { it.appointments }.sortedWith(compareBy({ it.startsAt.toInstant() }, { it.id }))
    val single = shown.singleOrNull()

    val rows = mutableListOf<Pair<Instant, TimelineItem>>()
    appointments.forEach { rows += it.startsAt.toInstant() to TimelineItem.Booked(it, it.phaseAt(now)) }
    if (single != null) {
        single.breaks.forEach { rows += it.start.toInstant() to TimelineItem.Break(it.start, it.end) }
        freeTime(single.workIntervals, single.appointments, now).forEach { (start, end) ->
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

/** Working intervals minus the appointments' occupied time (with buffers), from now on. */
private fun freeTime(
    work: List<TimeSpan>,
    appointments: List<CalendarAppointment>,
    now: Instant,
): List<Pair<OffsetDateTime, OffsetDateTime>> {
    val busy = appointments
        .map { it.startsAt.minusMinutes(it.bufferBeforeMin.toLong()) to it.endsAt.plusMinutes(it.bufferAfterMin.toLong()) }
        .sortedBy { it.first.toInstant() }
    val from = ceilToStep(now)
    val result = mutableListOf<Pair<OffsetDateTime, OffsetDateTime>>()
    work.sortedBy { it.start.toInstant() }.forEach { interval ->
        var cursor = interval.start
        if (cursor.toInstant().isBefore(from)) cursor = OffsetDateTime.ofInstant(from, interval.start.offset)
        for ((busyStart, busyEnd) in busy) {
            if (!busyEnd.toInstant().isAfter(cursor.toInstant())) continue
            if (!busyStart.toInstant().isBefore(interval.end.toInstant())) break
            if (busyStart.toInstant().isAfter(cursor.toInstant())) result += cursor to busyStart
            if (busyEnd.toInstant().isAfter(cursor.toInstant())) cursor = busyEnd.withOffsetSameInstant(interval.start.offset)
        }
        if (interval.end.toInstant().isAfter(cursor.toInstant())) result += cursor to interval.end
    }
    return result.filter { (start, end) -> Duration.between(start, end) >= MIN_FREE }
}

private fun ceilToStep(now: Instant): Instant {
    val step = FREE_STEP.seconds
    val seconds = now.epochSecond + if (now.nano > 0) 1 else 0
    return Instant.ofEpochSecond((seconds + step - 1) / step * step)
}

/** Free time shorter than this is not offered: no service fits. */
val MIN_FREE: Duration = Duration.ofMinutes(15)

/** Free time from now starts on a round time. */
val FREE_STEP: Duration = Duration.ofMinutes(5)
