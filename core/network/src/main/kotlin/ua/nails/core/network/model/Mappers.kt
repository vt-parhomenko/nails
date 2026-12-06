package ua.nails.core.network.model

import java.time.DayOfWeek
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentItem
import ua.nails.core.model.AppointmentSource
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.AvailabilityDay
import ua.nails.core.model.BookingRules
import ua.nails.core.model.BookingRulesPeriod
import ua.nails.core.model.Calendar
import ua.nails.core.model.CatalogCategory
import ua.nails.core.model.CatalogItem
import ua.nails.core.model.ConfirmationMode
import ua.nails.core.model.DayMinute
import ua.nails.core.model.ExceptionMode
import ua.nails.core.model.IntervalKind
import ua.nails.core.model.NewService
import ua.nails.core.model.RuleOverrides
import ua.nails.core.model.ScheduleException
import ua.nails.core.model.ScheduleExceptionDraft
import ua.nails.core.model.ScheduleInterval
import ua.nails.core.model.ServiceChanges
import ua.nails.core.model.StaffServiceSetting
import ua.nails.core.model.WeeklyTemplate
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
import ua.nails.core.model.InstagramShare
import ua.nails.core.model.TelegramShare
import ua.nails.core.model.TenantShare
import ua.nails.core.model.ViberShare
import ua.nails.core.model.StaffDay
import ua.nails.core.model.StaffMember
import ua.nails.core.model.StaffOffer
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TimeSpan
import ua.nails.core.network.NetworkJson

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
    description = description?.takeIf { it.isNotBlank() },
    catalogServiceId = catalogServiceId?.takeIf { it.isNotBlank() },
    catalogCategoryId = catalogCategoryId?.takeIf { it.isNotBlank() },
    bufferBeforeMin = bufferBeforeMin,
    bufferAfterMin = bufferAfterMin,
    isBookableOnline = isBookableOnline,
    comboItemIds = comboItemIds,
    aliases = aliases,
    version = version ?: 0,
)

internal fun CatalogCategoryDto.toModel(): CatalogCategory = CatalogCategory(
    id = id,
    code = code.orEmpty(),
    name = name?.takeIf { it.isNotBlank() } ?: code.orEmpty(),
    items = services.mapNotNull { item ->
        val name = item.name?.takeIf { it.isNotBlank() } ?: return@mapNotNull null
        CatalogItem(
            id = item.id,
            code = item.code.orEmpty(),
            name = name,
            categoryId = id,
            defaultKind = ServiceKind.fromApi(item.defaultKind),
            synonyms = item.synonyms.filter { it.isNotBlank() },
        )
    },
)

internal fun NewService.toDto(): CreateServiceDto = CreateServiceDto(
    kind = kind.apiValue,
    name = name.trim(),
    catalogServiceId = catalogServiceId,
    // The server takes the category of a catalog item itself.
    catalogCategoryId = catalogCategoryId.takeIf { catalogServiceId == null },
    description = description?.trim()?.takeIf { it.isNotEmpty() },
    durationMin = durationMin,
    priceAmount = priceMinor,
    priceIsFrom = priceIsFrom,
    bufferAfterMin = bufferAfterMin,
    isBookableOnline = isBookableOnline,
    isActive = isActive,
    comboItemIds = comboItemIds.takeIf { kind == ServiceKind.Combo },
    addonIds = addonIds.takeIf { kind != ServiceKind.Addon && it.isNotEmpty() },
    aliases = aliases.takeIf { it.isNotEmpty() },
)

/**
 * PATCH /services/{id} body: only the changed fields, an explicit `null` clears one (the JSON settings of the API
 * drop nulls of data classes, so the body is built by hand).
 */
internal fun ServiceChanges.toJson(): JsonObject = buildJsonObject {
    name?.let { put("name", it.trim()) }
    description?.let { put("description", it.value?.trim()?.takeIf(String::isNotEmpty)) }
    catalogServiceId?.let { put("catalog_service_id", it.value) }
    catalogCategoryId?.let { put("catalog_category_id", it.value) }
    durationMin?.let { put("duration_min", it) }
    priceMinor?.let { put("price_amount", it) }
    priceIsFrom?.let { put("price_is_from", it) }
    bufferAfterMin?.let { put("buffer_after_min", it.value) }
    isBookableOnline?.let { put("is_bookable_online", it) }
    isActive?.let { put("is_active", it) }
    position?.let { put("position", it) }
}

internal fun StaffServiceDto.toModel() = StaffServiceSetting(serviceId, isEnabled, priceAmount, durationMin)

internal fun StaffServiceSetting.toDto() = StaffServiceDto(serviceId, isEnabled, priceMinor, durationMin)

internal fun ScheduleIntervalDto.toModelOrNull(): ScheduleInterval? {
    val start = DayMinute.parse(start) ?: return null
    val end = DayMinute.parse(end) ?: return null
    return ScheduleInterval(
        weekday = weekday?.takeIf { it in 1..7 }?.let(DayOfWeek::of),
        start = start,
        end = end,
        kind = IntervalKind.fromApi(kind),
    )
}

internal fun ScheduleInterval.toDto() = ScheduleIntervalDto(
    weekday = weekday?.value,
    start = start.toString(),
    end = end.toString(),
    kind = kind.apiValue,
)

internal fun WeeklyTemplateDto.toModel() = WeeklyTemplate(
    id = id,
    validFrom = LocalDate.parse(validFrom),
    validTo = validTo?.let(LocalDate::parse),
    intervals = intervals.mapNotNull { it.toModelOrNull() },
)

internal fun ScheduleExceptionDto.toModel(): ScheduleException {
    val from = LocalDate.parse(dateFrom)
    return ScheduleException(
        id = id,
        staffId = staffId.orEmpty(),
        dateFrom = from,
        dateTo = dateTo?.let(LocalDate::parse) ?: from,
        mode = ExceptionMode.fromApi(mode),
        note = note?.takeIf { it.isNotBlank() },
        intervals = intervals.mapNotNull { it.toModelOrNull() },
        source = source,
        createdAt = createdAt?.let(OffsetDateTime::parse),
        version = version ?: 0,
    )
}

/** POST and PATCH of an exception: every field, `note: null` removes the note. */
internal fun ScheduleExceptionDraft.toJson(): JsonObject = buildJsonObject {
    put("date_from", dateFrom.toString())
    put("date_to", dateTo.toString())
    put("mode", mode.apiValue)
    put("note", note?.trim()?.takeIf { it.isNotEmpty() })
    put("intervals", intervalsJson(intervals.takeIf { mode.allowsIntervals }.orEmpty()))
}

internal fun BookingRulesDto.toModel() = BookingRules(
    minLeadMinutes = minLeadMinutes,
    horizonDays = horizonDays,
    slotStepMinutes = slotStepMinutes,
    bufferBeforeMin = bufferBeforeMin,
    bufferAfterMin = bufferAfterMin,
    compactionEnabled = compactionEnabled,
    compactionSlots = compactionSlots,
    confirmationMode = ConfirmationMode.fromApi(confirmationMode),
    allowAnyStaff = allowAnyStaff,
    remindersEnabled = remindersEnabled,
    reminderTime = reminderTime?.let(DayMinute::parse) ?: DayMinute.of(DEFAULT_REMINDER_HOUR),
    version = version ?: 0,
)

/** PUT /booking-rules: every field; `slot_step_minutes` must be there even when null (back to back). */
internal fun BookingRules.toJson(): JsonObject = buildJsonObject {
    put("min_lead_minutes", minLeadMinutes)
    put("horizon_days", horizonDays)
    put("slot_step_minutes", slotStepMinutes)
    put("default_buffer_before_min", bufferBeforeMin)
    put("default_buffer_after_min", bufferAfterMin)
    put("compaction_enabled", compactionEnabled)
    put("compaction_slots", compactionSlots)
    put("confirmation_mode", confirmationMode.apiValue)
    put("allow_any_staff", allowAnyStaff)
    put("reminders_enabled", remindersEnabled)
    put("reminder_time", reminderTime.toString())
}

internal fun BookingRulesPeriodDto.toModel() = BookingRulesPeriod(
    id = id,
    dateFrom = LocalDate.parse(dateFrom),
    dateTo = dateTo?.let(LocalDate::parse),
    rules = RuleOverrides(
        minLeadMinutes = minLeadMinutes,
        horizonDays = horizonDays,
        slotStepMinutes = slotStepMinutes,
        bufferBeforeMin = bufferBeforeMin,
        bufferAfterMin = bufferAfterMin,
        compactionEnabled = compactionEnabled,
        compactionSlots = compactionSlots,
        confirmationMode = confirmationMode?.let(ConfirmationMode::fromApi),
        allowAnyStaff = allowAnyStaff,
    ),
    version = version ?: 0,
)

/**
 * POST and PATCH of a period: the dates and every rule, an explicit `null` — «як у загальних правилах» (and an
 * open end for `date_to`). The server changes only what differs and checks only changed dates.
 */
internal fun periodJson(dateFrom: LocalDate, dateTo: LocalDate?, rules: RuleOverrides): JsonObject = buildJsonObject {
    put("date_from", dateFrom.toString())
    put("date_to", dateTo?.toString())
    put("min_lead_minutes", rules.minLeadMinutes)
    put("horizon_days", rules.horizonDays)
    put("slot_step_minutes", rules.slotStepMinutes)
    put("default_buffer_before_min", rules.bufferBeforeMin)
    put("default_buffer_after_min", rules.bufferAfterMin)
    put("compaction_enabled", rules.compactionEnabled)
    put("compaction_slots", rules.compactionSlots)
    put("confirmation_mode", rules.confirmationMode?.apiValue)
    put("allow_any_staff", rules.allowAnyStaff)
}

private const val DEFAULT_REMINDER_HOUR = 18

private fun intervalsJson(intervals: List<ScheduleInterval>): JsonArray =
    JsonArray(intervals.map { NetworkJson.encodeToJsonElement(ScheduleIntervalDto.serializer(), it.toDto()) })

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

internal fun TenantShareDto.toModel() = TenantShare(
    bookingUrl = bookingUrl,
    qrUrl = qrUrl,
    instagramBioUrl = instagramBioUrl,
    landingUrl = landingUrl,
    qrCaption = qrCaption,
    telegram = telegram?.let { TelegramShare(it.url, it.username, it.hasMainWebApp, it.status) },
    instagram = instagram?.let { InstagramShare(it.url, it.username) },
    viber = viber?.let { ViberShare(it.url) },
)
