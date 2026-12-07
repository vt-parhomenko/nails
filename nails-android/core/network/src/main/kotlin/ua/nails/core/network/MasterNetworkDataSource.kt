package ua.nails.core.network

import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.temporal.ChronoUnit
import javax.inject.Inject
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.MultipartBody
import okhttp3.RequestBody.Companion.toRequestBody
import ua.nails.core.model.CreditUsage
import ua.nails.core.model.Landing
import ua.nails.core.model.LandingDraft
import ua.nails.core.model.LandingPhotoSlot
import ua.nails.core.model.PhotoUpload
import ua.nails.core.model.PortfolioItem
import ua.nails.core.model.StaffChanges
import ua.nails.core.model.StaffDetails
import ua.nails.core.model.StatsSummary
import ua.nails.core.model.TenantProfile
import ua.nails.core.model.TenantProfileChanges
import ua.nails.core.model.Appointment
import ua.nails.core.model.BookingRules
import ua.nails.core.model.BookingRulesPeriod
import ua.nails.core.model.CatalogCategory
import ua.nails.core.model.NewService
import ua.nails.core.model.RuleOverrides
import ua.nails.core.model.ScheduleException
import ua.nails.core.model.ScheduleExceptionDraft
import ua.nails.core.model.ScheduleInterval
import ua.nails.core.model.ServiceChanges
import ua.nails.core.model.StaffServiceSetting
import ua.nails.core.model.WeeklyTemplate
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Calendar
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.Client
import ua.nails.core.model.ClientChanges
import ua.nails.core.model.ClientMerge
import ua.nails.core.model.ClientSummary
import ua.nails.core.model.Me
import ua.nails.core.model.NewAppointment
import ua.nails.core.model.NewClient
import ua.nails.core.model.Page
import ua.nails.core.model.Reschedule
import ua.nails.core.model.Service
import ua.nails.core.model.StaffAvailability
import ua.nails.core.model.TenantShare
import ua.nails.core.network.model.AddonIdsDto
import ua.nails.core.network.model.AliasesDto
import ua.nails.core.network.model.BlockClientDto
import ua.nails.core.network.model.ComboItemsDto
import ua.nails.core.network.model.StaffServicesDto
import ua.nails.core.network.model.WeeklyTemplateBodyDto
import ua.nails.core.network.model.PortfolioOrderDto
import ua.nails.core.network.model.periodJson
import ua.nails.core.network.model.toJson
import ua.nails.core.network.model.CancelDto
import ua.nails.core.network.model.CompleteDto
import ua.nails.core.network.model.DecisionDto
import ua.nails.core.network.model.MergeClientsDto
import ua.nails.core.network.model.TokenRequestDto
import ua.nails.core.network.model.UpdateAppointmentDto
import ua.nails.core.network.model.toClient
import ua.nails.core.network.model.toDto
import ua.nails.core.network.model.toModel
import ua.nails.core.network.model.toSummaryOrNull

/** Typed access to the master API; every call returns [ApiResult] instead of throwing. */
interface MasterNetworkDataSource {
    suspend fun issueToken(phone: String, code: String, deviceId: String, deviceName: String): ApiResult<IssuedToken>

    suspend fun logout(): ApiResult<Unit>

    suspend fun me(): ApiResult<Me>

    /**
     * All appointments that start in the inclusive date range (at most [MAX_APPOINTMENT_DAYS] days), following
     * cursor pages, sorted by start. Empty [statuses] — any status; [staffId] null — every master the user sees.
     */
    suspend fun appointments(
        from: LocalDate,
        to: LocalDate,
        statuses: Set<AppointmentStatus> = emptySet(),
        staffId: String? = null,
    ): ApiResult<List<Appointment>>

    /** One appointment with every field, `version` included (architecture 7.19). */
    suspend fun appointment(id: String): ApiResult<Appointment>

    /** Booking by the master; [idempotencyKey] — new per user action, the same for a retry of it (7.8). */
    suspend fun createAppointment(appointment: NewAppointment, idempotencyKey: String): ApiResult<Appointment>

    /** PATCH of the master's note; null or blank removes it. [version] goes to `If-Match`. */
    suspend fun updateStaffNote(id: String, version: Long, note: String?): ApiResult<Appointment>

    /** PATCH of the paid amount of a completed appointment, in kopiyky. */
    suspend fun updateFinalPrice(id: String, version: Long, amountMinor: Long): ApiResult<Appointment>

    /** A status action; [version] (optional) goes to `If-Match`, so a stale screen gets 412. */
    suspend fun appointmentAction(id: String, action: AppointmentAction, version: Long?): ApiResult<Appointment>

    suspend fun reschedule(id: String, reschedule: Reschedule, version: Long?): ApiResult<Appointment>

    /** All services of the tenant, inactive and add-ons too, by position. */
    suspend fun services(): ApiResult<List<Service>>

    /** The standard catalog: active categories with active items, in order (architecture 4.3.1). */
    suspend fun catalog(): ApiResult<List<CatalogCategory>>

    suspend fun service(id: String): ApiResult<Service>

    /** Owner only; a combo with its parts, a main service or a combo with its add-ons, everyday names. */
    suspend fun createService(service: NewService): ApiResult<Service>

    /** Only the given fields change; [version] goes to `If-Match`. */
    suspend fun updateService(id: String, version: Long, changes: ServiceChanges): ApiResult<Service>

    /** A part of a live combo — 409 `service_in_use` (its combos in the `combos` extension). */
    suspend fun deleteService(id: String): ApiResult<Unit>

    suspend fun setComboItems(id: String, itemIds: List<String>): ApiResult<Service>

    suspend fun setServiceAddons(id: String, addonIds: List<String>): ApiResult<Service>

    suspend fun setServiceAliases(id: String, aliases: List<String>): ApiResult<Service>

    /** How the master does every live service. */
    suspend fun staffServices(staffId: String): ApiResult<List<StaffServiceSetting>>

    /** The master's settings whole; default ones are not sent (the server keeps only differences). */
    suspend fun setStaffServices(staffId: String, settings: List<StaffServiceSetting>): ApiResult<List<StaffServiceSetting>>

    /** Versions of the weekly template in force from today and later (architecture 7.17). */
    suspend fun scheduleTemplates(staffId: String): ApiResult<List<WeeklyTemplate>>

    /** The weekly template whole from [validFrom] (null — today); the versions as after the change. */
    suspend fun setScheduleTemplate(staffId: String, validFrom: LocalDate?, intervals: List<ScheduleInterval>): ApiResult<List<WeeklyTemplate>>

    /** Exceptions touching [from]..[to], at most [MAX_SCHEDULE_DAYS] days. */
    suspend fun scheduleExceptions(staffId: String, from: LocalDate, to: LocalDate): ApiResult<List<ScheduleException>>

    suspend fun createScheduleException(staffId: String, exception: ScheduleExceptionDraft): ApiResult<ScheduleException>

    /** Every field of the exception as given; [version] goes to `If-Match`. */
    suspend fun updateScheduleException(staffId: String, id: String, version: Long, exception: ScheduleExceptionDraft): ApiResult<ScheduleException>

    suspend fun deleteScheduleException(staffId: String, id: String): ApiResult<Unit>

    /** The general booking rules (architecture 7.18). */
    suspend fun bookingRules(): ApiResult<BookingRules>

    /** Owner only; every field ([BookingRules.version] is not sent: a whole replacement). */
    suspend fun setBookingRules(rules: BookingRules): ApiResult<BookingRules>

    suspend fun bookingRulesPeriods(): ApiResult<List<BookingRulesPeriod>>

    suspend fun createBookingRulesPeriod(dateFrom: LocalDate, dateTo: LocalDate?, rules: RuleOverrides): ApiResult<BookingRulesPeriod>

    /** The dates and every rule of the period as given; [version] goes to `If-Match`. */
    suspend fun updateBookingRulesPeriod(
        id: String,
        version: Long,
        dateFrom: LocalDate,
        dateTo: LocalDate?,
        rules: RuleOverrides,
    ): ApiResult<BookingRulesPeriod>

    suspend fun deleteBookingRulesPeriod(id: String): ApiResult<Unit>

    /** Best matches of [query] (name, its everyday forms, phone digits), at most [limit]. */
    suspend fun searchClients(query: String, limit: Int): ApiResult<List<ClientSummary>>

    /**
     * One page of clients (architecture 7.20): without [query] — by name, continued with [cursor]; with [query] — the
     * best matches only, never a next page. [blockedOnly] — the blacklist.
     */
    suspend fun clients(query: String?, blockedOnly: Boolean, cursor: String?, pageSize: Int): ApiResult<Page<Client>>

    suspend fun client(id: String): ApiResult<Client>

    suspend fun createClient(client: NewClient): ApiResult<Client>

    /** Only the given fields change; [version] goes to `If-Match` (412 when someone changed the client meanwhile). */
    suspend fun updateClient(id: String, version: Long, changes: ClientChanges): ApiResult<Client>

    /** Owner only. Null or blank [reason] — none. */
    suspend fun blockClient(id: String, reason: String?): ApiResult<Client>

    suspend fun unblockClient(id: String): ApiResult<Client>

    /** Appointments of the client, newest first, one page. */
    suspend fun clientHistory(id: String, cursor: String?, pageSize: Int): ApiResult<Page<Appointment>>

    /** [fromId] becomes part of [intoId] (owner only). */
    suspend fun mergeClients(fromId: String, intoId: String): ApiResult<ClientMerge>

    suspend fun revertClientMerge(mergeId: String): ApiResult<ClientMerge>

    /**
     * Free windows for the master (audience STAFF), at most [MAX_CALENDAR_DAYS] days. [staff] — a `staff_id`,
     * [STAFF_ANY] (owner only) or null for the user themselves. [excludeAppointmentId] — the appointment being
     * rescheduled: its own time counts as free (an appointment the user cannot see — 422).
     */
    suspend fun staffAvailability(
        serviceId: String,
        addonIds: List<String>,
        staff: String?,
        from: LocalDate,
        to: LocalDate,
        excludeAppointmentId: String? = null,
    ): ApiResult<StaffAvailability>

    /** Calendar of the inclusive date range, at most [MAX_CALENDAR_DAYS] days (architecture 7.12). */
    suspend fun calendar(from: LocalDate, to: LocalDate): ApiResult<Calendar>

    /**
     * The day grid's free slots (architecture 7.24) of the inclusive date range, at most [MAX_SLOT_DAYS] days.
     * [serviceId] (+ [addonIds]) — one reference service for every master; null — each master's shortest online one.
     * A service the masters cannot take — 422 `errors.service` (`errors.addons`).
     */
    suspend fun calendarSlots(from: LocalDate, to: LocalDate, serviceId: String? = null, addonIds: List<String> = emptyList()): ApiResult<CalendarSlots>

    /** Links for «Поділитись» (architecture 7.4, 10.10); `telegram` is null until a bot is connected (stage 2). */
    suspend fun tenantShare(): ApiResult<TenantShare>

    /** A new subscriber token of the realtime hub; one per SSE connection (architecture 7.7, [RealtimeClient]). */
    suspend fun realtimeToken(): ApiResult<RealtimeToken>

    /** The tenant profile (architecture 7.15): name, address, contacts — what the landing and «Поділитись» show. */
    suspend fun tenantProfile(): ApiResult<TenantProfile>

    /** Owner only; [version] goes to `If-Match`. A taken or reserved `slug` — 422 `errors.slug`. */
    suspend fun updateTenantProfile(version: Long, changes: TenantProfileChanges): ApiResult<TenantProfile>

    /** Masters for «Майстри» (architecture 7.21, 10.8): all of them for the owner, inactive too, by `position`. */
    suspend fun staff(): ApiResult<List<StaffDetails>>

    /** Owner only; [version] goes to `If-Match`. Yourself or the last active master off — 422 `errors.is_active`. */
    suspend fun updateStaff(id: String, version: Long, changes: StaffChanges): ApiResult<StaffDetails>

    /** The landing draft with the state of publication (architecture 7.23). */
    suspend fun landing(): ApiResult<Landing>

    /** Owner only: the whole editable part of the draft; the page changes only on [publishLanding]. */
    suspend fun updateLanding(draft: LandingDraft): ApiResult<Landing>

    suspend fun publishLanding(): ApiResult<Landing>

    /** Owner only; the photo stays `processing` for a few seconds. */
    suspend fun setLandingPhoto(slot: LandingPhotoSlot, photo: PhotoUpload): ApiResult<Landing>

    suspend fun removeLandingPhoto(slot: LandingPhotoSlot): ApiResult<Landing>

    /** Every photo of the portfolio in the order of the page. */
    suspend fun portfolio(): ApiResult<List<PortfolioItem>>

    /** Owner only; the photo becomes the last one. More than [PortfolioItem.MAX_ITEMS] — 422 `photo`. */
    suspend fun addPortfolioItem(photo: PhotoUpload, caption: String?): ApiResult<PortfolioItem>

    /** Null or blank [caption] removes it; [version] goes to `If-Match`. */
    suspend fun updatePortfolioCaption(id: String, version: Long, caption: String?): ApiResult<PortfolioItem>

    suspend fun deletePortfolioItem(id: String): ApiResult<Unit>

    /** [ids] — every photo exactly once, in the new order. */
    suspend fun reorderPortfolio(ids: List<String>): ApiResult<List<PortfolioItem>>

    /** Statistics of [from]..[to] (inclusive, at most [MAX_APPOINTMENT_DAYS] days); [staffId] — one master (owner). */
    suspend fun statsSummary(from: LocalDate, to: LocalDate, staffId: String?): ApiResult<StatsSummary>

    /** Credits for AI and SMS in percent (plan 1.5.1). */
    suspend fun usage(): ApiResult<CreditUsage>

    companion object {
        /** Server limit of GET /calendar and GET /availability. */
        const val MAX_CALENDAR_DAYS = 42

        /** Server limit of GET /calendar/slots (inclusive days). */
        const val MAX_SLOT_DAYS = 7

        /** Server limit of GET /appointments (inclusive days). */
        const val MAX_APPOINTMENT_DAYS = 366

        /** `staff=any` of GET /availability: any master who does the choice (studio owner). */
        const val STAFF_ANY = "any"

        /** Server limit of GET /staff/{id}/schedule/exceptions (inclusive days). */
        const val MAX_SCHEDULE_DAYS = 366
    }
}

data class IssuedToken(val token: String, val expiresAt: OffsetDateTime?)

internal class RetrofitMasterNetworkDataSource @Inject constructor(
    private val api: MasterApi,
    private val json: Json,
) : MasterNetworkDataSource {

    override suspend fun issueToken(
        phone: String,
        code: String,
        deviceId: String,
        deviceName: String,
    ): ApiResult<IssuedToken> = apiCall(json) {
        val dto = api.issueToken(TokenRequestDto(phone, code, deviceId, deviceName))
        IssuedToken(dto.token, dto.expiresAt?.let(OffsetDateTime::parse))
    }

    override suspend fun logout(): ApiResult<Unit> = apiCall(json) { api.logout() }

    override suspend fun me(): ApiResult<Me> = apiCall(json) { api.me().toModel() }

    override suspend fun appointments(
        from: LocalDate,
        to: LocalDate,
        statuses: Set<AppointmentStatus>,
        staffId: String?,
    ): ApiResult<List<Appointment>> {
        require(!to.isBefore(from)) { "Empty range $from..$to" }
        require(ChronoUnit.DAYS.between(from, to) < MasterNetworkDataSource.MAX_APPOINTMENT_DAYS) {
            "GET /appointments allows at most ${MasterNetworkDataSource.MAX_APPOINTMENT_DAYS} days: $from..$to"
        }
        val statusValues = statuses.filter { it != AppointmentStatus.Unknown }.map { it.apiValue }.sorted()
        return apiCall(json) {
            val result = mutableListOf<Appointment>()
            var cursor: String? = null
            var pages = 0
            do {
                val page = api.appointments(
                    from = from.toString(),
                    to = to.toString(),
                    cursor = cursor,
                    statuses = statusValues,
                    staff = staffId,
                    perPage = PER_PAGE,
                )
                page.data.mapTo(result) { it.toModel() }
                val next = page.meta?.nextCursor?.takeIf { it.isNotBlank() }
                check(next == null || next != cursor) { "Server repeated cursor $next" }
                cursor = next
                pages++
            } while (cursor != null && pages < MAX_PAGES)
            check(cursor == null) { "More than $MAX_PAGES pages of appointments for $from..$to" }
            result.sortedBy { it.startsAt }
        }
    }

    override suspend fun appointment(id: String): ApiResult<Appointment> = apiCall(json) { api.appointment(id).toModel() }

    override suspend fun createAppointment(appointment: NewAppointment, idempotencyKey: String): ApiResult<Appointment> =
        apiCall(json) { api.createAppointment(idempotencyKey, appointment.toDto()).toModel() }

    override suspend fun updateStaffNote(id: String, version: Long, note: String?): ApiResult<Appointment> =
        // An empty string removes the note: nulls are not sent at all (NetworkJson).
        apiCall(json) { api.updateAppointment(id, version, UpdateAppointmentDto(staffNote = note?.trim().orEmpty())).toModel() }

    override suspend fun updateFinalPrice(id: String, version: Long, amountMinor: Long): ApiResult<Appointment> =
        apiCall(json) { api.updateAppointment(id, version, UpdateAppointmentDto(finalPriceAmount = amountMinor)).toModel() }

    override suspend fun appointmentAction(id: String, action: AppointmentAction, version: Long?): ApiResult<Appointment> =
        apiCall(json) {
            when (action) {
                is AppointmentAction.Confirm -> api.confirmAppointment(id, version, DecisionDto(action.notifyClient))
                is AppointmentAction.Decline -> api.declineAppointment(id, version, DecisionDto(action.notifyClient))
                is AppointmentAction.Cancel ->
                    api.cancelAppointment(id, version, CancelDto(action.reason.apiValue, action.notifyClient))
                is AppointmentAction.Complete -> api.completeAppointment(id, version, CompleteDto(action.finalPriceMinor))
                AppointmentAction.NoShow -> api.markNoShow(id, version)
            }.toModel()
        }

    override suspend fun reschedule(id: String, reschedule: Reschedule, version: Long?): ApiResult<Appointment> =
        apiCall(json) { api.rescheduleAppointment(id, version, reschedule.toDto()).toModel() }

    override suspend fun services(): ApiResult<List<Service>> =
        apiCall(json) { api.services().data.map { it.toModel() }.sortedWith(compareBy({ it.position }, { it.name })) }

    override suspend fun catalog(): ApiResult<List<CatalogCategory>> =
        apiCall(json) { api.catalog().data.map { it.toModel() }.filter { it.items.isNotEmpty() } }

    override suspend fun service(id: String): ApiResult<Service> = apiCall(json) { api.service(id).toModel() }

    override suspend fun createService(service: NewService): ApiResult<Service> =
        apiCall(json) { api.createService(service.toDto()).toModel() }

    override suspend fun updateService(id: String, version: Long, changes: ServiceChanges): ApiResult<Service> =
        apiCall(json) { api.updateService(id, version, changes.toJson()).toModel() }

    override suspend fun deleteService(id: String): ApiResult<Unit> = apiCall(json) { api.deleteService(id) }

    override suspend fun setComboItems(id: String, itemIds: List<String>): ApiResult<Service> =
        apiCall(json) { api.setComboItems(id, ComboItemsDto(itemIds)).toModel() }

    override suspend fun setServiceAddons(id: String, addonIds: List<String>): ApiResult<Service> =
        apiCall(json) { api.setServiceAddons(id, AddonIdsDto(addonIds)).toModel() }

    override suspend fun setServiceAliases(id: String, aliases: List<String>): ApiResult<Service> =
        apiCall(json) { api.setServiceAliases(id, AliasesDto(aliases.map { it.trim() }.filter { it.isNotEmpty() })).toModel() }

    override suspend fun staffServices(staffId: String): ApiResult<List<StaffServiceSetting>> =
        apiCall(json) { api.staffServices(staffId).data.map { it.toModel() } }

    override suspend fun setStaffServices(staffId: String, settings: List<StaffServiceSetting>): ApiResult<List<StaffServiceSetting>> =
        apiCall(json) {
            val body = StaffServicesDto(settings.filterNot { it.isDefault }.distinctBy { it.serviceId }.map { it.toDto() })
            api.setStaffServices(staffId, body).data.map { it.toModel() }
        }

    override suspend fun scheduleTemplates(staffId: String): ApiResult<List<WeeklyTemplate>> =
        apiCall(json) { api.scheduleTemplates(staffId).data.map { it.toModel() }.sortedBy { it.validFrom } }

    override suspend fun setScheduleTemplate(
        staffId: String,
        validFrom: LocalDate?,
        intervals: List<ScheduleInterval>,
    ): ApiResult<List<WeeklyTemplate>> = apiCall(json) {
        val body = WeeklyTemplateBodyDto(validFrom?.toString(), intervals.map { it.toDto() })
        api.setScheduleTemplate(staffId, body).data.map { it.toModel() }.sortedBy { it.validFrom }
    }

    override suspend fun scheduleExceptions(staffId: String, from: LocalDate, to: LocalDate): ApiResult<List<ScheduleException>> {
        require(!to.isBefore(from)) { "Empty range $from..$to" }
        require(ChronoUnit.DAYS.between(from, to) < MasterNetworkDataSource.MAX_SCHEDULE_DAYS) {
            "GET /schedule/exceptions allows at most ${MasterNetworkDataSource.MAX_SCHEDULE_DAYS} days: $from..$to"
        }
        return apiCall(json) { api.scheduleExceptions(staffId, from.toString(), to.toString()).data.map { it.toModel() } }
    }

    override suspend fun createScheduleException(staffId: String, exception: ScheduleExceptionDraft): ApiResult<ScheduleException> =
        apiCall(json) { api.createScheduleException(staffId, exception.toJson()).toModel() }

    override suspend fun updateScheduleException(
        staffId: String,
        id: String,
        version: Long,
        exception: ScheduleExceptionDraft,
    ): ApiResult<ScheduleException> = apiCall(json) { api.updateScheduleException(staffId, id, version, exception.toJson()).toModel() }

    override suspend fun deleteScheduleException(staffId: String, id: String): ApiResult<Unit> =
        apiCall(json) { api.deleteScheduleException(staffId, id) }

    override suspend fun bookingRules(): ApiResult<BookingRules> = apiCall(json) { api.bookingRules().toModel() }

    override suspend fun setBookingRules(rules: BookingRules): ApiResult<BookingRules> =
        apiCall(json) { api.setBookingRules(rules.toJson()).toModel() }

    override suspend fun bookingRulesPeriods(): ApiResult<List<BookingRulesPeriod>> =
        apiCall(json) { api.bookingRulesPeriods().data.map { it.toModel() }.sortedBy { it.dateFrom } }

    override suspend fun createBookingRulesPeriod(dateFrom: LocalDate, dateTo: LocalDate?, rules: RuleOverrides): ApiResult<BookingRulesPeriod> =
        apiCall(json) { api.createBookingRulesPeriod(periodJson(dateFrom, dateTo, rules)).toModel() }

    override suspend fun updateBookingRulesPeriod(
        id: String,
        version: Long,
        dateFrom: LocalDate,
        dateTo: LocalDate?,
        rules: RuleOverrides,
    ): ApiResult<BookingRulesPeriod> = apiCall(json) { api.updateBookingRulesPeriod(id, version, periodJson(dateFrom, dateTo, rules)).toModel() }

    override suspend fun deleteBookingRulesPeriod(id: String): ApiResult<Unit> = apiCall(json) { api.deleteBookingRulesPeriod(id) }

    override suspend fun searchClients(query: String, limit: Int): ApiResult<List<ClientSummary>> =
        apiCall(json) { api.clients(query.trim(), limit).data.mapNotNull { it.toSummaryOrNull() } }

    override suspend fun clients(query: String?, blockedOnly: Boolean, cursor: String?, pageSize: Int): ApiResult<Page<Client>> =
        apiCall(json) {
            val search = query?.trim()?.takeIf { it.isNotEmpty() }
            val page = api.clients(
                query = search,
                perPage = pageSize,
                blocked = if (blockedOnly) 1 else null,
                // A search answers with one page only: no cursor goes with it.
                cursor = if (search == null) cursor else null,
            )
            Page(page.data.map { it.toClient() }, page.meta?.nextCursor?.takeIf { it.isNotBlank() && search == null })
        }

    override suspend fun client(id: String): ApiResult<Client> = apiCall(json) { api.client(id).toClient() }

    override suspend fun createClient(client: NewClient): ApiResult<Client> = apiCall(json) { api.createClient(client.toDto()).toClient() }

    override suspend fun updateClient(id: String, version: Long, changes: ClientChanges): ApiResult<Client> =
        apiCall(json) { api.updateClient(id, version, changes.toDto()).toClient() }

    override suspend fun blockClient(id: String, reason: String?): ApiResult<Client> =
        apiCall(json) { api.blockClient(id, BlockClientDto(reason?.trim()?.takeIf { it.isNotEmpty() })).toClient() }

    override suspend fun unblockClient(id: String): ApiResult<Client> = apiCall(json) { api.unblockClient(id).toClient() }

    override suspend fun clientHistory(id: String, cursor: String?, pageSize: Int): ApiResult<Page<Appointment>> =
        apiCall(json) {
            val page = api.clientHistory(id, pageSize, cursor)
            Page(page.data.map { it.toModel() }, page.meta?.nextCursor?.takeIf { it.isNotBlank() })
        }

    override suspend fun mergeClients(fromId: String, intoId: String): ApiResult<ClientMerge> =
        apiCall(json) { api.mergeClients(MergeClientsDto(fromId, intoId)).toModel() }

    override suspend fun revertClientMerge(mergeId: String): ApiResult<ClientMerge> =
        apiCall(json) { api.revertClientMerge(mergeId).toModel() }

    override suspend fun staffAvailability(
        serviceId: String,
        addonIds: List<String>,
        staff: String?,
        from: LocalDate,
        to: LocalDate,
        excludeAppointmentId: String?,
    ): ApiResult<StaffAvailability> {
        require(!to.isBefore(from)) { "Empty range $from..$to" }
        require(ChronoUnit.DAYS.between(from, to) < MasterNetworkDataSource.MAX_CALENDAR_DAYS) {
            "GET /availability allows at most ${MasterNetworkDataSource.MAX_CALENDAR_DAYS} days: $from..$to"
        }
        return apiCall(json) { api.availability(serviceId, addonIds, staff, from.toString(), to.toString(), excludeAppointmentId).toModel() }
    }

    override suspend fun calendar(from: LocalDate, to: LocalDate): ApiResult<Calendar> {
        require(!to.isBefore(from)) { "Empty range $from..$to" }
        require(ChronoUnit.DAYS.between(from, to) < MasterNetworkDataSource.MAX_CALENDAR_DAYS) {
            "GET /calendar allows at most ${MasterNetworkDataSource.MAX_CALENDAR_DAYS} days: $from..$to"
        }
        return apiCall(json) { api.calendar(from.toString(), to.toString()).toModel() }
    }

    override suspend fun calendarSlots(from: LocalDate, to: LocalDate, serviceId: String?, addonIds: List<String>): ApiResult<CalendarSlots> {
        require(!to.isBefore(from)) { "Empty range $from..$to" }
        require(ChronoUnit.DAYS.between(from, to) < MasterNetworkDataSource.MAX_SLOT_DAYS) {
            "GET /calendar/slots allows at most ${MasterNetworkDataSource.MAX_SLOT_DAYS} days: $from..$to"
        }
        require(serviceId != null || addonIds.isEmpty()) { "Add-ons need a service" }
        return apiCall(json) { api.calendarSlots(from.toString(), to.toString(), serviceId, addonIds).toModel() }
    }

    override suspend fun tenantShare(): ApiResult<TenantShare> = apiCall(json) { api.tenantShare().toModel() }

    override suspend fun tenantProfile(): ApiResult<TenantProfile> = apiCall(json) { api.tenantProfile().toModel() }

    override suspend fun updateTenantProfile(version: Long, changes: TenantProfileChanges): ApiResult<TenantProfile> =
        apiCall(json) { api.updateTenantProfile(version, changes.toJson()).toModel() }

    override suspend fun staff(): ApiResult<List<StaffDetails>> = apiCall(json) { api.staff().data.map { it.toModel() } }

    override suspend fun updateStaff(id: String, version: Long, changes: StaffChanges): ApiResult<StaffDetails> =
        apiCall(json) { api.updateStaff(id, version, changes.toJson()).toModel() }

    override suspend fun landing(): ApiResult<Landing> = apiCall(json) { api.landing().toModel() }

    override suspend fun updateLanding(draft: LandingDraft): ApiResult<Landing> = apiCall(json) { api.updateLanding(draft.toJson()).toModel() }

    override suspend fun publishLanding(): ApiResult<Landing> = apiCall(json) { api.publishLanding().toModel() }

    override suspend fun setLandingPhoto(slot: LandingPhotoSlot, photo: PhotoUpload): ApiResult<Landing> =
        apiCall(json) { api.setLandingPhoto(slot.apiValue, photo.part()).toModel() }

    override suspend fun removeLandingPhoto(slot: LandingPhotoSlot): ApiResult<Landing> =
        apiCall(json) { api.removeLandingPhoto(slot.apiValue).toModel() }

    override suspend fun portfolio(): ApiResult<List<PortfolioItem>> =
        apiCall(json) { api.portfolio().data.map { it.toModel() }.sortedBy { it.position } }

    override suspend fun addPortfolioItem(photo: PhotoUpload, caption: String?): ApiResult<PortfolioItem> = apiCall(json) {
        val text = caption?.trim()?.takeIf(String::isNotEmpty)?.toRequestBody(TEXT_PLAIN)
        api.addPortfolioItem(photo.part(), text).toModel()
    }

    override suspend fun updatePortfolioCaption(id: String, version: Long, caption: String?): ApiResult<PortfolioItem> = apiCall(json) {
        api.updatePortfolioItem(id, version, buildJsonObject { put("caption", caption?.trim()?.takeIf(String::isNotEmpty)) }).toModel()
    }

    override suspend fun deletePortfolioItem(id: String): ApiResult<Unit> = apiCall(json) { api.deletePortfolioItem(id) }

    override suspend fun reorderPortfolio(ids: List<String>): ApiResult<List<PortfolioItem>> =
        apiCall(json) { api.reorderPortfolio(PortfolioOrderDto(ids)).data.map { it.toModel() }.sortedBy { it.position } }

    override suspend fun statsSummary(from: LocalDate, to: LocalDate, staffId: String?): ApiResult<StatsSummary> {
        require(!to.isBefore(from)) { "Empty range $from..$to" }
        require(ChronoUnit.DAYS.between(from, to) < MasterNetworkDataSource.MAX_APPOINTMENT_DAYS) {
            "GET /stats/summary allows at most ${MasterNetworkDataSource.MAX_APPOINTMENT_DAYS} days: $from..$to"
        }
        return apiCall(json) { api.statsSummary(from.toString(), to.toString(), staffId).toModel() }
    }

    override suspend fun usage(): ApiResult<CreditUsage> = apiCall(json) { api.usage().toModel() }

    /** The multipart field `photo` of the landing and portfolio uploads. */
    private fun PhotoUpload.part(): MultipartBody.Part =
        MultipartBody.Part.createFormData("photo", fileName, bytes.toRequestBody(mimeType.toMediaType()))

    override suspend fun realtimeToken(): ApiResult<RealtimeToken> = apiCall(json) {
        val dto = api.realtimeToken()
        RealtimeToken(dto.token, dto.expiresAt?.let(OffsetDateTime::parse), dto.subscribeUrl)
    }

    private companion object {
        const val MAX_PAGES = 20

        /** Page size of GET /appointments: fewer round trips, the server allows up to 100. */
        const val PER_PAGE = 100

        val TEXT_PLAIN = "text/plain; charset=utf-8".toMediaType()
    }
}
