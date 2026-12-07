package ua.nails.core.ui.format

import java.text.NumberFormat
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.ZonedDateTime
import java.time.format.DateTimeFormatter
import java.util.Locale
import ua.nails.core.model.Money

/**
 * Dates, times and amounts for the interface. The UI is Ukrainian only (specification): format with the uk locale,
 * not the device locale; times in the tenant time zone.
 */
object UkFormats {
    val UK: Locale = Locale.forLanguageTag("uk")
    private val time = DateTimeFormatter.ofPattern("HH:mm", UK)
    private val dayMonth = DateTimeFormatter.ofPattern("d MMMM", UK)
    private val dayMonthYear = DateTimeFormatter.ofPattern("d MMMM yyyy", UK)
    private val weekday = DateTimeFormatter.ofPattern("EEEE", UK)
    private val weekdayShort = DateTimeFormatter.ofPattern("EE", UK)
    private val dayOnly = DateTimeFormatter.ofPattern("d", UK)

    fun time(moment: OffsetDateTime, zone: ZoneId): String = time.format(moment.atZoneSameInstant(zone))

    fun time(moment: ZonedDateTime): String = time.format(moment)

    /** "7 грудня", or "7 грудня 2027" when the year is not the current one. */
    fun dayMonth(date: LocalDate, today: LocalDate): String =
        (if (date.year == today.year) dayMonth else dayMonthYear).format(date)

    fun weekday(date: LocalDate): String = weekday.format(date).replaceFirstChar { it.titlecase(UK) }

    /** "Пн", "Вт"… for week columns. */
    fun weekdayShort(date: LocalDate): String = weekdayShort.format(date).replaceFirstChar { it.titlecase(UK) }

    /** "Понеділок, 7 грудня" (with the year when it is not the current one). */
    fun weekdayDayMonth(date: LocalDate, today: LocalDate): String = "${weekday(date)}, ${dayMonth(date, today)}"

    /** "7–13 грудня", "29 грудня – 4 січня" (years when not the current one). */
    fun dateRange(from: LocalDate, to: LocalDate, today: LocalDate): String = when {
        from.year == to.year && from.month == to.month -> "${dayOnly.format(from)}–${dayMonth(to, today)}"
        from.year == to.year && from.year == today.year -> "${dayMonth.format(from)} – ${dayMonth.format(to)}"
        else -> "${dayMonthYear.format(from)} – ${dayMonthYear.format(to)}"
    }

    /** Amount without currency sign: "600", "1 250", "650,50". */
    fun amount(money: Money): String {
        val format = NumberFormat.getNumberInstance(UK).apply {
            val fractional = money.amountMinor % 100 != 0L
            minimumFractionDigits = if (fractional) 2 else 0
            maximumFractionDigits = 2
        }
        return format.format(money.amountMinor / 100.0)
    }
}
