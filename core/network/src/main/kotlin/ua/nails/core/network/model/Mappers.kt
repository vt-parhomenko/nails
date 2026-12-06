package ua.nails.core.network.model

import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentItem
import ua.nails.core.model.AppointmentSource
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.AvailabilityDay
import ua.nails.core.model.Calendar
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.Client
import ua.nails.core.model.ClientChanges
import ua.nails.core.model.ClientChoice
import ua.nails.core.model.ClientMerge
import ua.nails.core.model.ClientSummary
import ua.nails.core.model.Me
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Money
import ua.nails.core.model.NewAppointment
import ua.nails.core.model.NewClient
import ua.nails.core.model.Reschedule
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.Session
import ua.nails.core.model.Slot
import ua.nails.core.model.SlotAlternative
import ua.nails.core.model.StaffAvailability
import ua.nails.core.model.StaffDay
import ua.nails.core.model.StaffMember
import ua.nails.core.model.StaffOffer
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TimeSpan

internal const val DEFAULT_CURRENCY = "UAH"

internal fun AppointmentDto.toModel(): Appointment {
    val currency = currency ?: DEFAULT_CURRENCY
    return Appointment(
        id = id,
        status = AppointmentStatus.fromApi(status),
        startsAt = OffsetDateTime.parse(startsAt),
        endsAt = OffsetDateTime.parse(endsAt),
        clientName = client?.displayName?.takeIf { it.isNotBlank() } ?: clientNameSnapshot?.takeIf { it.isNotBlank() },
        clientPhone = client?.phone?.takeIf { it.isNotBlank() },
        items = items.mapNotNull { item ->
            val name = item.name?.takeIf(String::isNotBlank) ?: return@mapNotNull null
            AppointmentItem(
                serviceId = item.serviceId,
                name = name,
                kind = ServiceKind.fromApi(item.kind),
                durationMin = item.durationMin,
                price = item.priceAmount?.let { Money(it, currency) },
            )
        },
        totalPrice = totalPriceAmount?.let { Money(it, currency) },
        clientComment = clientComment?.takeIf { it.isNotBlank() },
        staffNote = staffNote?.takeIf { it.isNotBlank() },
        staffId = staffId,
        clientId = client?.id,
        source = AppointmentSource.fromApi(source),
        referralSrc = referralSrc?.takeIf { it.isNotBlank() },
        totalDurationMin = totalDurationMin,
        finalPrice = finalPriceAmount?.let { Money(it, currency) },
        outsideHours = outsideHours,
        confirmedAt = confirmedAt?.let(OffsetDateTime::parse),
        cancelledAt = cancelledAt?.let(OffsetDateTime::parse),
        cancelledBy = cancelledBy?.takeIf { it.isNotBlank() },
        cancelReason = cancelReason?.takeIf { it.isNotBlank() },
        version = version,
    )
}

internal fun ServiceDto.toModel(): Service = Service(
    id = id,
    kind = ServiceKind.fromApi(kind),
    name = name?.takeIf { it.isNotBlank() } ?: id,
    durationMin = durationMin,
    price = Money(priceAmount, currency ?: DEFAULT_CURRENCY),
    priceIsFrom = priceIsFrom,
    isActive = isActive,
    position = position,
    addonIds = addonIds,
)

/** A card of the client endpoints; `id` is always there (unlike a client inside an appointment). */
internal fun ClientDto.toClient(): Client = Client(
    id = requireNotNull(id) { "Client without id" },
    displayName = displayName?.takeIf { it.isNotBlank() }.orEmpty(),
    phone = phone?.takeIf { it.isNotBlank() },
    notes = notes?.takeIf { it.isNotBlank() },
    firstChannel = firstChannel?.takeIf { it.isNotBlank() },
    createdByStaffId = createdByStaffId,
    preferredStaffId = preferredStaffId,
    isBlocked = isBlocked,
    blockedAt = blockedAt?.let(OffsetDateTime::parse),
    blockedReason = blockedReason?.takeIf { it.isNotBlank() },
    blockedBy = blockedBy,
    visitsCount = visitsCount,
    completedVisitsCount = completedVisitsCount,
    noShowCount = noShowCount,
    lastVisitAt = lastVisitAt?.let(OffsetDateTime::parse),
    createdAt = createdAt?.let(OffsetDateTime::parse),
    version = version ?: 0,
)

internal fun ClientMergeDto.toModel(): ClientMerge = ClientMerge(
    id = id,
    fromClientId = fromClientId,
    intoClientId = intoClientId,
    createdAt = createdAt?.let(OffsetDateTime::parse),
    revertedAt = revertedAt?.let(OffsetDateTime::parse),
    fromClient = fromClient.toClient(),
    intoClient = intoClient.toClient(),
)

internal fun NewClient.toDto(): CreateClientDto = CreateClientDto(
    displayName = displayName.trim(),
    phone = phone?.takeIf { it.isNotBlank() },
    notes = notes?.trim()?.takeIf { it.isNotEmpty() },
)

internal fun ClientChanges.toDto(): UpdateClientDto = UpdateClientDto(
    displayName = displayName?.trim(),
    phone = phone?.trim(),
    notes = notes?.trim(),
)

internal fun ClientDto.toSummaryOrNull(): ClientSummary? {
    val id = id ?: return null
    return ClientSummary(
        id = id,
        displayName = displayName?.takeIf { it.isNotBlank() }.orEmpty(),
        phone = phone?.takeIf { it.isNotBlank() },
        isBlocked = isBlocked,
        visitsCount = visitsCount,
    )
}

internal fun StaffAvailabilityDto.toModel(): StaffAvailability {
    val currency = currency ?: DEFAULT_CURRENCY
    return StaffAvailability(
        serviceId = serviceId,
        staffId = staffId,
        timeZone = zoneOrDefault(timezone),
        offers = staff.map { StaffOffer(it.staffId, it.durationMin, Money(it.priceAmount, currency)) },
        days = days.map { day ->
            AvailabilityDay(
                date = LocalDate.parse(day.date),
                slots = day.slots.map {
                    Slot(
                        start = OffsetDateTime.parse(it.start),
                        end = OffsetDateTime.parse(it.end),
                        recommended = it.recommended,
                        staffIds = it.staffIds,
                    )
                },
            )
        },
    )
}

internal fun SlotAlternativeDto.toModel() =
    SlotAlternative(OffsetDateTime.parse(start), OffsetDateTime.parse(end), staffId?.takeIf { it.isNotBlank() })

internal fun NewAppointment.toDto(): CreateAppointmentDto = CreateAppointmentDto(
    clientId = (client as? ClientChoice.Existing)?.id,
    client = (client as? ClientChoice.New)?.let { NewClientDto(it.name, it.phone) },
    serviceId = serviceId,
    addonIds = addonIds.takeIf { it.isNotEmpty() },
    staffId = staffId,
    start = start.format(API_MOMENT),
    outsideHours = outsideHours.takeIf { it },
    notifyClient = notifyClient,
    staffNote = staffNote?.takeIf { it.isNotBlank() },
)

internal fun Reschedule.toDto(): RescheduleDto = RescheduleDto(
    start = start.format(API_MOMENT),
    staffId = staffId,
    serviceId = serviceId,
    // With another service the add-ons are sent too, even none: they replace the old ones.
    addonIds = if (serviceId != null) addonIds else null,
    outsideHours = outsideHours.takeIf { it },
    notifyClient = notifyClient,
)

/** `2026-12-08T10:15:00+02:00`: the pattern of `start` in the API (architecture 7.1), always with seconds. */
internal val API_MOMENT: DateTimeFormatter = DateTimeFormatter.ofPattern("yyyy-MM-dd'T'HH:mm:ssXXX")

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
