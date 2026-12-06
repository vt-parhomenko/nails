package ua.nails.core.data

import java.time.LocalDate
import ua.nails.core.model.StaffChanges
import ua.nails.core.model.StaffDetails
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.BookingRules
import ua.nails.core.model.BookingRulesPeriod
import ua.nails.core.model.Calendar
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.CatalogCategory
import ua.nails.core.model.Client
import ua.nails.core.model.ClientChanges
import ua.nails.core.model.ClientMerge
import ua.nails.core.model.ClientSummary
import ua.nails.core.model.Me
import ua.nails.core.model.TenantShare
import ua.nails.core.model.NewAppointment
import ua.nails.core.model.NewClient
import ua.nails.core.model.NewService
import ua.nails.core.model.Page
import ua.nails.core.model.Reschedule
import ua.nails.core.model.RuleOverrides
import ua.nails.core.model.ScheduleException
import ua.nails.core.model.ScheduleExceptionDraft
import ua.nails.core.model.ScheduleInterval
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceChanges
import ua.nails.core.model.StaffAvailability
import ua.nails.core.model.StaffServiceSetting
import ua.nails.core.model.WeeklyTemplate
import ua.nails.core.model.CreditUsage
import ua.nails.core.model.Landing
import ua.nails.core.model.LandingDraft
import ua.nails.core.model.LandingPhotoSlot
import ua.nails.core.model.PhotoUpload
import ua.nails.core.model.PortfolioItem
import ua.nails.core.model.StatsSummary
import ua.nails.core.model.TenantProfile
import ua.nails.core.model.TenantProfileChanges
import ua.nails.core.network.ApiResult
import ua.nails.core.network.IssuedToken
import ua.nails.core.network.MasterNetworkDataSource
import ua.nails.core.network.RealtimeToken

/** Base of network fakes: every call a test does not expect fails loudly; a fake overrides what it serves. */
internal abstract class UnusedNetwork : MasterNetworkDataSource {
    override suspend fun issueToken(phone: String, code: String, deviceId: String, deviceName: String): ApiResult<IssuedToken> =
        error("not used")

    override suspend fun logout(): ApiResult<Unit> = error("not used")

    override suspend fun me(): ApiResult<Me> = error("not used")

    override suspend fun appointments(
        from: LocalDate,
        to: LocalDate,
        statuses: Set<AppointmentStatus>,
        staffId: String?,
    ): ApiResult<List<Appointment>> = error("not used")

    override suspend fun appointment(id: String): ApiResult<Appointment> = error("not used")

    override suspend fun createAppointment(appointment: NewAppointment, idempotencyKey: String): ApiResult<Appointment> =
        error("not used")

    override suspend fun updateStaffNote(id: String, version: Long, note: String?): ApiResult<Appointment> = error("not used")

    override suspend fun updateFinalPrice(id: String, version: Long, amountMinor: Long): ApiResult<Appointment> = error("not used")

    override suspend fun appointmentAction(id: String, action: AppointmentAction, version: Long?): ApiResult<Appointment> =
        error("not used")

    override suspend fun reschedule(id: String, reschedule: Reschedule, version: Long?): ApiResult<Appointment> = error("not used")

    override suspend fun services(): ApiResult<List<Service>> = error("not used")

    override suspend fun searchClients(query: String, limit: Int): ApiResult<List<ClientSummary>> = error("not used")

    override suspend fun clients(query: String?, blockedOnly: Boolean, cursor: String?, pageSize: Int): ApiResult<Page<Client>> =
        error("not used")

    override suspend fun client(id: String): ApiResult<Client> = error("not used")

    override suspend fun createClient(client: NewClient): ApiResult<Client> = error("not used")

    override suspend fun updateClient(id: String, version: Long, changes: ClientChanges): ApiResult<Client> = error("not used")

    override suspend fun blockClient(id: String, reason: String?): ApiResult<Client> = error("not used")

    override suspend fun unblockClient(id: String): ApiResult<Client> = error("not used")

    override suspend fun clientHistory(id: String, cursor: String?, pageSize: Int): ApiResult<Page<Appointment>> = error("not used")

    override suspend fun mergeClients(fromId: String, intoId: String): ApiResult<ClientMerge> = error("not used")

    override suspend fun revertClientMerge(mergeId: String): ApiResult<ClientMerge> = error("not used")

    override suspend fun staffAvailability(
        serviceId: String,
        addonIds: List<String>,
        staff: String?,
        from: LocalDate,
        to: LocalDate,
        excludeAppointmentId: String?,
    ): ApiResult<StaffAvailability> = error("not used")

    override suspend fun calendar(from: LocalDate, to: LocalDate): ApiResult<Calendar> = error("not used")

    override suspend fun calendarSlots(from: LocalDate, to: LocalDate, serviceId: String?, addonIds: List<String>): ApiResult<CalendarSlots> =
        error("not used")

    override suspend fun catalog(): ApiResult<List<CatalogCategory>> = error("not used")

    override suspend fun service(id: String): ApiResult<Service> = error("not used")

    override suspend fun createService(service: NewService): ApiResult<Service> = error("not used")

    override suspend fun updateService(id: String, version: Long, changes: ServiceChanges): ApiResult<Service> = error("not used")

    override suspend fun deleteService(id: String): ApiResult<Unit> = error("not used")

    override suspend fun setComboItems(id: String, itemIds: List<String>): ApiResult<Service> = error("not used")

    override suspend fun setServiceAddons(id: String, addonIds: List<String>): ApiResult<Service> = error("not used")

    override suspend fun setServiceAliases(id: String, aliases: List<String>): ApiResult<Service> = error("not used")

    override suspend fun staffServices(staffId: String): ApiResult<List<StaffServiceSetting>> = error("not used")

    override suspend fun setStaffServices(staffId: String, settings: List<StaffServiceSetting>): ApiResult<List<StaffServiceSetting>> =
        error("not used")

    override suspend fun scheduleTemplates(staffId: String): ApiResult<List<WeeklyTemplate>> = error("not used")

    override suspend fun setScheduleTemplate(
        staffId: String,
        validFrom: LocalDate?,
        intervals: List<ScheduleInterval>,
    ): ApiResult<List<WeeklyTemplate>> = error("not used")

    override suspend fun scheduleExceptions(staffId: String, from: LocalDate, to: LocalDate): ApiResult<List<ScheduleException>> =
        error("not used")

    override suspend fun createScheduleException(staffId: String, exception: ScheduleExceptionDraft): ApiResult<ScheduleException> =
        error("not used")

    override suspend fun updateScheduleException(
        staffId: String,
        id: String,
        version: Long,
        exception: ScheduleExceptionDraft,
    ): ApiResult<ScheduleException> = error("not used")

    override suspend fun deleteScheduleException(staffId: String, id: String): ApiResult<Unit> = error("not used")

    override suspend fun bookingRules(): ApiResult<BookingRules> = error("not used")

    override suspend fun setBookingRules(rules: BookingRules): ApiResult<BookingRules> = error("not used")

    override suspend fun bookingRulesPeriods(): ApiResult<List<BookingRulesPeriod>> = error("not used")

    override suspend fun createBookingRulesPeriod(dateFrom: LocalDate, dateTo: LocalDate?, rules: RuleOverrides): ApiResult<BookingRulesPeriod> =
        error("not used")

    override suspend fun updateBookingRulesPeriod(
        id: String,
        version: Long,
        dateFrom: LocalDate,
        dateTo: LocalDate?,
        rules: RuleOverrides,
    ): ApiResult<BookingRulesPeriod> = error("not used")

    override suspend fun deleteBookingRulesPeriod(id: String): ApiResult<Unit> = error("not used")

    override suspend fun tenantShare(): ApiResult<TenantShare> = error("not used")

    override suspend fun realtimeToken(): ApiResult<RealtimeToken> = error("not used")

    override suspend fun tenantProfile(): ApiResult<TenantProfile> = error("not used")

    override suspend fun updateTenantProfile(version: Long, changes: TenantProfileChanges): ApiResult<TenantProfile> = error("not used")

    override suspend fun staff(): ApiResult<List<StaffDetails>> = error("not used")

    override suspend fun updateStaff(id: String, version: Long, changes: StaffChanges): ApiResult<StaffDetails> = error("not used")

    override suspend fun landing(): ApiResult<Landing> = error("not used")

    override suspend fun updateLanding(draft: LandingDraft): ApiResult<Landing> = error("not used")

    override suspend fun publishLanding(): ApiResult<Landing> = error("not used")

    override suspend fun setLandingPhoto(slot: LandingPhotoSlot, photo: PhotoUpload): ApiResult<Landing> = error("not used")

    override suspend fun removeLandingPhoto(slot: LandingPhotoSlot): ApiResult<Landing> = error("not used")

    override suspend fun portfolio(): ApiResult<List<PortfolioItem>> = error("not used")

    override suspend fun addPortfolioItem(photo: PhotoUpload, caption: String?): ApiResult<PortfolioItem> = error("not used")

    override suspend fun updatePortfolioCaption(id: String, version: Long, caption: String?): ApiResult<PortfolioItem> = error("not used")

    override suspend fun deletePortfolioItem(id: String): ApiResult<Unit> = error("not used")

    override suspend fun reorderPortfolio(ids: List<String>): ApiResult<List<PortfolioItem>> = error("not used")

    override suspend fun statsSummary(from: LocalDate, to: LocalDate, staffId: String?): ApiResult<StatsSummary> = error("not used")

    override suspend fun usage(): ApiResult<CreditUsage> = error("not used")
}
