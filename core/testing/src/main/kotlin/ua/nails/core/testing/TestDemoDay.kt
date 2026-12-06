package ua.nails.core.testing

import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.boolean
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.int
import kotlinx.serialization.json.intOrNull
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.long
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.FreeSlot
import ua.nails.core.model.NotOfferedReason
import ua.nails.core.model.OnlineBooking
import ua.nails.core.model.SlotService
import ua.nails.core.model.StaffDay
import ua.nails.core.model.StaffMember
import ua.nails.core.model.StaffSlotDay
import ua.nails.core.model.StaffSlots
import ua.nails.core.model.TimeSpan

/**
 * Real answers of the demo account (plan 1.4.13), recorded from a local server stack on 2026-12-07 at 01:14 Kyiv time
 * (`main` 69ec30f; the same files as the `calendar_*` fixtures of `:core:network`, README there): GET /calendar and
 * GET /calendar/slots. The day grid's screenshot tests draw them, so what is checked is what the master sees.
 *
 * - [GRID_DAY] 2026-12-10: nine appointments, a break 13:00–14:00 (an `add_break` exception), a free 45 minutes at
 *   11:30 and 15 minutes at 15:30 where nothing fits;
 * - [QUIET_DAY] 2026-12-08: the three demo appointments, no break; slots open for clients and held back by compaction;
 * - [TODAY] 2026-12-07 with booking rules made stricter for the recording (minimum lead 10 h, horizon 2 days) and
 *   an extra night interval 00:00–03:00: every reason a slot can have;
 * - the studio `demo-studio` on [QUIET_DAY]: two masters with an empty day.
 */
object TestDemoDay {
    val KYIV: ZoneId = ZoneId.of("Europe/Kyiv")
    val TODAY: LocalDate = LocalDate.of(2026, 12, 7)
    val QUIET_DAY: LocalDate = LocalDate.of(2026, 12, 8)
    val GRID_DAY: LocalDate = LocalDate.of(2026, 12, 10)
    const val STAFF_ID = "01a24d9d-416a-7abc-9b95-e1ad5496b828"

    /** Masters of `demo-studio` as GET /me lists them. */
    val STUDIO_STAFF = listOf(
        StaffMember("01a24d9d-4299-7f1e-8b34-44a000f65fca", "Олена"),
        StaffMember("01a24d9d-42b0-7333-8c59-d6b83025fd06", "Марія"),
    )

    /** GET /calendar 2026-12-08..10 of the solo demo account. */
    val calendar: Map<LocalDate, CalendarDay> by lazy { calendar("calendar.json") }

    /** GET /calendar/slots 2026-12-08..10 (each master's shortest online service: «Експрес-манікюр», 45 min). */
    val slots: CalendarSlots by lazy { slots("calendar_slots.json") }

    /** GET /calendar for [TODAY] and its slots with the stricter rules. */
    val todayCalendar: Map<LocalDate, CalendarDay> by lazy { calendar("calendar_today.json") }
    val todaySlots: CalendarSlots by lazy { slots("calendar_slots_today.json") }

    /** GET /calendar/slots of [QUIET_DAY] with the master's online booking off. */
    val bookingOffSlots: CalendarSlots by lazy { slots("calendar_slots_booking_off.json") }

    val studioCalendar: Map<LocalDate, CalendarDay> by lazy { calendar("studio_calendar.json") }
    val studioSlots: CalendarSlots by lazy { slots("studio_calendar_slots.json") }

    /** Only the days of [date] of [answer]: the screen asks GET /calendar/slots one day at a time. */
    fun CalendarSlots.only(date: LocalDate): CalendarSlots =
        copy(from = date, to = date, staff = staff.map { it.copy(days = it.days.filter { day -> day.date == date }) })

    private fun read(name: String): JsonObject {
        val text = requireNotNull(TestDemoDay::class.java.getResourceAsStream("/demo/$name")) { "no test data $name" }
            .bufferedReader().use { it.readText() }
        return Json.parseToJsonElement(text).jsonObject.getValue("data").jsonObject
    }

    private fun calendar(name: String): Map<LocalDate, CalendarDay> {
        val data = read(name)
        val version = data.getValue("calendar_version").jsonPrimitive.long
        return data.getValue("days").jsonArray.associate { dayElement ->
            val day = dayElement.jsonObject
            val date = LocalDate.parse(day.string("date"))
            date to CalendarDay(
                date = date,
                staff = day.getValue("staff").jsonArray.map { staffElement ->
                    val staff = staffElement.jsonObject
                    val staffId = staff.string("staff_id")
                    StaffDay(
                        staffId = staffId,
                        workIntervals = staff.getValue("work_intervals").spans(),
                        breaks = staff.getValue("breaks").spans(),
                        appointments = staff.getValue("appointments").jsonArray.map { element ->
                            val appointment = element.jsonObject
                            CalendarAppointment(
                                id = appointment.string("id"),
                                staffId = staffId,
                                status = AppointmentStatus.fromApi(appointment.string("status")),
                                startsAt = OffsetDateTime.parse(appointment.string("starts_at")),
                                endsAt = OffsetDateTime.parse(appointment.string("ends_at")),
                                bufferBeforeMin = appointment.getValue("buffer_before_min").jsonPrimitive.int,
                                bufferAfterMin = appointment.getValue("buffer_after_min").jsonPrimitive.int,
                                clientName = appointment["client_name"]?.jsonPrimitive?.contentOrNull,
                                serviceNames = appointment.getValue("service_names").jsonArray.map { it.jsonPrimitive.content },
                            )
                        },
                    )
                },
                calendarVersion = version,
            )
        }
    }

    private fun slots(name: String): CalendarSlots {
        val data = read(name)
        return CalendarSlots(
            from = LocalDate.parse(data.string("from")),
            to = LocalDate.parse(data.string("to")),
            timeZone = ZoneId.of(data.string("timezone")),
            calendarVersion = data.getValue("calendar_version").jsonPrimitive.long,
            asOf = OffsetDateTime.parse(data.string("as_of")),
            serviceId = data["service_id"]?.jsonPrimitive?.contentOrNull,
            addonIds = data.getValue("addon_ids").jsonArray.map { it.jsonPrimitive.content },
            staff = data.getValue("staff").jsonArray.map { staffElement ->
                val staff = staffElement.jsonObject
                val service = (staff["service"] as? JsonObject)
                StaffSlots(
                    staffId = staff.string("staff_id"),
                    onlineBooking = OnlineBooking.fromApi(staff.string("online_booking")),
                    service = service?.let { SlotService(it.string("id"), it.string("name"), it.getValue("duration_min").jsonPrimitive.int) },
                    days = staff.getValue("days").jsonArray.map { dayElement ->
                        val day = dayElement.jsonObject
                        StaffSlotDay(
                            date = LocalDate.parse(day.string("date")),
                            stepMin = day["slot_step_min"]?.jsonPrimitive?.intOrNull,
                            slots = day.getValue("slots").jsonArray.map { slotElement ->
                                val slot = slotElement.jsonObject
                                FreeSlot(
                                    start = OffsetDateTime.parse(slot.string("start")),
                                    end = OffsetDateTime.parse(slot.string("end")),
                                    offered = slot.getValue("offered").jsonPrimitive.boolean,
                                    notOfferedReason = NotOfferedReason.fromApi(slot["not_offered_reason"]?.jsonPrimitive?.contentOrNull),
                                )
                            },
                        )
                    },
                )
            },
        )
    }

    private fun JsonObject.string(key: String): String = getValue(key).jsonPrimitive.content

    private fun JsonElement.spans(): List<TimeSpan> = jsonArray.map {
        val span = it.jsonObject
        TimeSpan(OffsetDateTime.parse(span.string("start")), OffsetDateTime.parse(span.string("end")))
    }
}
