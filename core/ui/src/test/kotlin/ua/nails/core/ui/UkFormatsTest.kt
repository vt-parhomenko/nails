package ua.nails.core.ui

import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import org.junit.Assert.assertEquals
import org.junit.Test
import ua.nails.core.model.Money
import ua.nails.core.ui.format.UkFormats

class UkFormatsTest {
    private val today = LocalDate.of(2026, 12, 7)

    @Test
    fun datesAndTimesAreUkrainianInTheTenantZone() {
        assertEquals("10:00", UkFormats.time(OffsetDateTime.parse("2026-12-07T08:00:00Z"), ZoneId.of("Europe/Kyiv")))
        assertEquals("7 грудня", UkFormats.dayMonth(today, today))
        assertEquals("1 січня 2027", UkFormats.dayMonth(LocalDate.of(2027, 1, 1), today))
        assertEquals("Понеділок", UkFormats.weekday(today))
    }

    @Test
    fun amountsHaveKopiykyOnlyWhenNeeded() {
        assertEquals("650", UkFormats.amount(Money(65_000, "UAH")))
        assertEquals("650,50", UkFormats.amount(Money(65_050, "UAH")))
        assertEquals("1 250", UkFormats.amount(Money(125_000, "UAH")))
    }
}
