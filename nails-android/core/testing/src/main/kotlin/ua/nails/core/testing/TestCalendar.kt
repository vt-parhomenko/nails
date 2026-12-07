package ua.nails.core.testing

import java.time.LocalDate
import java.time.ZoneId
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.StaffDay
import ua.nails.core.model.TimeSpan

/** Calendar test data in Kyiv time: a working day 09:00–18:00 with a 13:00–14:00 break. */
object TestCalendar {
    val KYIV: ZoneId = ZoneId.of("Europe/Kyiv")

    fun appointment(
        id: String,
        date: LocalDate,
        hour: Int,
        staffId: String = "s1",
        client: String? = "Олена",
        services: List<String> = listOf("Манікюр"),
        status: AppointmentStatus = AppointmentStatus.Confirmed,
    ) = CalendarAppointment(
        id = id,
        staffId = staffId,
        status = status,
        startsAt = date.atTime(hour, 0).atZone(KYIV).toOffsetDateTime(),
        endsAt = date.atTime(hour + 1, 0).atZone(KYIV).toOffsetDateTime(),
        bufferBeforeMin = 0,
        bufferAfterMin = 15,
        clientName = client,
        serviceNames = services,
    )

    fun day(date: LocalDate, vararg appointments: CalendarAppointment): CalendarDay {
        val staffIds = (listOf("s1") + appointments.map { it.staffId }).distinct()
        return CalendarDay(
            date = date,
            staff = staffIds.map { staffId ->
                StaffDay(
                    staffId = staffId,
                    workIntervals = listOf(span(date, 9, 13), span(date, 14, 18)),
                    breaks = listOf(span(date, 13, 14)),
                    appointments = appointments.filter { it.staffId == staffId },
                )
            },
        )
    }

    private fun span(date: LocalDate, from: Int, to: Int) =
        TimeSpan(date.atTime(from, 0).atZone(KYIV).toOffsetDateTime(), date.atTime(to, 0).atZone(KYIV).toOffsetDateTime())
}
