package ua.nails.core.network.model

import java.time.OffsetDateTime
import java.time.ZoneId
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Me
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Money
import ua.nails.core.model.Session
import ua.nails.core.model.StaffMember
import ua.nails.core.model.TenantMode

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
    tenantMode = if (tenant.mode == "studio") TenantMode.Studio else TenantMode.Solo,
    timeZone = tenant.timezone?.let { runCatching { ZoneId.of(it) }.getOrNull() } ?: Session.DEFAULT_TIME_ZONE,
    role = if (role == "owner") MembershipRole.Owner else MembershipRole.Master,
    staff = staff.map { StaffMember(it.id, it.displayName.orEmpty()) },
)
