package ua.nails.core.model

import java.time.Duration
import java.time.Instant
import java.time.OffsetDateTime

/**
 * Free working time of this master's day: working intervals minus appointments with their buffers, only from [now]
 * on (rounded up to [FREE_TIME_STEP]) and at least [MIN_FREE_TIME] long. The calendar does not compute free windows
 * (architecture 7.12); exact windows for a service come from GET /availability. Shared by the day screen
 * («Сьогодні», plan 1.4.2) and the home screen widget (plan 1.4.11), so both show the same free time.
 */
fun StaffDay.freeTime(now: Instant): List<TimeSpan> {
    val busy = appointments
        .map { it.startsAt.minusMinutes(it.bufferBeforeMin.toLong()) to it.endsAt.plusMinutes(it.bufferAfterMin.toLong()) }
        .sortedBy { it.first.toInstant() }
    val from = ceilToStep(now)
    val result = mutableListOf<TimeSpan>()
    workIntervals.sortedBy { it.start.toInstant() }.forEach { interval ->
        var cursor = interval.start
        if (cursor.toInstant().isBefore(from)) cursor = OffsetDateTime.ofInstant(from, interval.start.offset)
        for ((busyStart, busyEnd) in busy) {
            if (!busyEnd.toInstant().isAfter(cursor.toInstant())) continue
            if (!busyStart.toInstant().isBefore(interval.end.toInstant())) break
            if (busyStart.toInstant().isAfter(cursor.toInstant())) result += TimeSpan(cursor, busyStart)
            if (busyEnd.toInstant().isAfter(cursor.toInstant())) cursor = busyEnd.withOffsetSameInstant(interval.start.offset)
        }
        if (interval.end.toInstant().isAfter(cursor.toInstant())) result += TimeSpan(cursor, interval.end)
    }
    return result.filter { Duration.between(it.start, it.end) >= MIN_FREE_TIME }
}

private fun ceilToStep(now: Instant): Instant {
    val step = FREE_TIME_STEP.seconds
    val seconds = now.epochSecond + if (now.nano > 0) 1 else 0
    return Instant.ofEpochSecond((seconds + step - 1) / step * step)
}

/** Free time shorter than this is not offered: no service fits. */
val MIN_FREE_TIME: Duration = Duration.ofMinutes(15)

/** Free time from now starts on a round time. */
val FREE_TIME_STEP: Duration = Duration.ofMinutes(5)
