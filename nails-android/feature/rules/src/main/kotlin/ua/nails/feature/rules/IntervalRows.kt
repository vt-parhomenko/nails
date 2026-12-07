package ua.nails.feature.rules

import java.time.DayOfWeek
import ua.nails.core.model.DayMinute
import ua.nails.core.model.IntervalKind
import ua.nails.core.model.ScheduleInterval

/**
 * An editable row of working time or a break. [key] stays the same while the master edits it, so the server's
 * error for `intervals.N` lands on the row the master sees.
 */
data class IntervalRow(
    val key: Int,
    val start: DayMinute,
    val end: DayMinute,
    val kind: IntervalKind = IntervalKind.Work,
) {
    val isValid: Boolean get() = end > start
}

/** Default rows for a new working day or exception (09:00–18:00, a break 13:00–14:00). */
internal object DefaultHours {
    val WORK_START = DayMinute.of(9)
    val WORK_END = DayMinute.of(18)
    val BREAK_START = DayMinute.of(13)
    val BREAK_END = DayMinute.of(14)
}

/**
 * What the server answered about rows: messages of `intervals.N…` keyed by the row that was sent as N, and the rest
 * (a field-level message like «intervals» or an unknown key) for the whole form.
 */
internal data class IntervalErrors(val byRow: Map<Int, String>, val other: List<String>)

/**
 * Splits 422 `errors` (architecture 7.17: `intervals.N.start`, `intervals.N`, `intervals`…) by row. [sentKeys] — the
 * row keys in the order they were sent; [field] — the name of the list in the request.
 */
internal fun intervalErrors(fieldErrors: Map<String, List<String>>, sentKeys: List<Int>, field: String = "intervals"): IntervalErrors {
    val byRow = mutableMapOf<Int, String>()
    val other = mutableListOf<String>()
    val pattern = Regex("""^${Regex.escape(field)}\.(\d+)(\..*)?$""")
    fieldErrors.toSortedMap().forEach { (name, messages) ->
        val message = messages.firstOrNull() ?: return@forEach
        val index = pattern.matchEntire(name)?.groupValues?.get(1)?.toIntOrNull()
        val key = index?.let { sentKeys.getOrNull(it) }
        if (key != null) byRow.putIfAbsent(key, message) else if (name == field || name.startsWith("$field.")) other += message
    }
    return IntervalErrors(byRow, other)
}

/** Rows of [day] as the API wants them; [day] null — every day of an exception's period. */
internal fun List<IntervalRow>.toIntervals(day: DayOfWeek?): List<ScheduleInterval> =
    map { ScheduleInterval(day, it.start, it.end, it.kind) }

/** Work first, then breaks, each by start: the order the master reads a day in. */
internal fun List<IntervalRow>.ordered(): List<IntervalRow> = sortedWith(compareBy({ it.kind != IntervalKind.Work }, { it.start }, { it.key }))
