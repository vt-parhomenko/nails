package ua.nails.core.network.model

import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Calendar
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.Me
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Money
import ua.nails.core.model.Session
import ua.nails.core.model.StaffDay
import ua.nails.core.model.StaffMember
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TimeSpan

internal const val DEFAULT_CURRENCY = "UAH"

internal fun AppointmentDto.toModel(): Appointment = Appointment(
    id = id,
    status = AppointmentStatus.fromApi(status),
    startsAt = OffsetDateTime.parse(startsAt),
    endsAt = OffsetDateTime.parse(endsAt),
    clientName = client?.displayName?.takeIf { it.isNotBlank() } ?: clientNameSnapshot?.takeIf { it.isNotBlank() },
    clientPhone = client?.phone,
    services = items.mapNotNull { it.name?.takeIf(String::isNotBlank) },
    totalPrice = totalPriceAmount?.let { Money(it, currency ?: DEFAULT_CURRENCY) },
    clientComment = clientComment?.takeIf { it.isNotBlank() },
    staffNote = staffNote?.takeIf { it.isNotBlank() },
)

internal fun MeDto.toModel(): Me = Me(
    userId = user.id,
    userName = user.name,
    tenantId = tenant.id,
    tenantName = tenant.name,
    tenantMode = TenantMode.fromApi(tenant.mode),
    timeZone = zoneOrDefault(tenant.timezone),
    role = MembershipRole.fromApi(role),
    staff = staff.map { StaffMember(it.id, it.displayName.orEmpty()) },
    userPhone = user.phone,
    staffId = staffId,
)

internal fun CalendarDto.toModel(): Calendar = Calendar(
    from = LocalDate.parse(from),
    to = LocalDate.parse(to),
    timeZone = zoneOrDefault(timezone),
    calendarVersion = calendarVersion,
    days = days.map { day ->
        CalendarDay(
            date = LocalDate.parse(day.date),
            staff = day.staff.map { staff ->
                StaffDay(
                    staffId = staff.staffId,
                    workIntervals = staff.workIntervals.map { it.toModel() },
                    breaks = staff.breaks.map { it.toModel() },
                    appointments = staff.appointments.map { it.toModel(staff.staffId) },
                )
            },
        )
    },
)

private fun TimeSpanDto.toModel() = TimeSpan(OffsetDateTime.parse(start), OffsetDateTime.parse(end))

private fun CalendarAppointmentDto.toModel(staffId: String) = CalendarAppointment(
    id = id,
    staffId = staffId,
    status = AppointmentStatus.fromApi(status),
    startsAt = OffsetDateTime.parse(startsAt),
    endsAt = OffsetDateTime.parse(endsAt),
    bufferBeforeMin = bufferBeforeMin,
    bufferAfterMin = bufferAfterMin,
    clientName = clientName?.takeIf { it.isNotBlank() },
    serviceNames = serviceNames.filter { it.isNotBlank() },
)

private fun zoneOrDefault(id: String?): ZoneId =
    id?.let { runCatching { ZoneId.of(it) }.getOrNull() } ?: Session.DEFAULT_TIME_ZONE
