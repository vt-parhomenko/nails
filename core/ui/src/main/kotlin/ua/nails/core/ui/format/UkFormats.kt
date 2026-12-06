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

    fun time(moment: OffsetDateTime, zone: ZoneId): String = time.format(moment.atZoneSameInstant(zone))

    fun time(moment: ZonedDateTime): String = time.format(moment)

    /** "7 грудня", or "7 грудня 2027" when the year is not the current one. */
    fun dayMonth(date: LocalDate, today: LocalDate): String =
        (if (date.year == today.year) dayMonth else dayMonthYear).format(date)

    fun weekday(date: LocalDate): String = weekday.format(date).replaceFirstChar { it.titlecase(UK) }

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
