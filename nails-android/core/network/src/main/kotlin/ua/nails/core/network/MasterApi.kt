package ua.nails.core.network

import kotlinx.serialization.json.JsonObject
import okhttp3.MultipartBody
import okhttp3.RequestBody
import retrofit2.http.Body
import retrofit2.http.DELETE
import retrofit2.http.GET
import retrofit2.http.Header
import retrofit2.http.Multipart
import retrofit2.http.PATCH
import retrofit2.http.POST
import retrofit2.http.Part
import retrofit2.http.PUT
import retrofit2.http.Path
import retrofit2.http.Query
import ua.nails.core.network.model.AddonIdsDto
import ua.nails.core.network.model.AliasesDto
import ua.nails.core.network.model.BookingRulesDto
import ua.nails.core.network.model.BookingRulesPeriodDto
import ua.nails.core.network.model.CatalogCategoryDto
import ua.nails.core.network.model.ComboItemsDto
import ua.nails.core.network.model.CreateServiceDto
import ua.nails.core.network.model.ScheduleExceptionDto
import ua.nails.core.network.model.StaffServiceDto
import ua.nails.core.network.model.StaffServicesDto
import ua.nails.core.network.model.WeeklyTemplateBodyDto
import ua.nails.core.network.model.WeeklyTemplateDto
import ua.nails.core.network.model.AppointmentDto
import ua.nails.core.network.model.BlockClientDto
import ua.nails.core.network.model.CalendarDto
import ua.nails.core.network.model.CalendarSlotsDto
import ua.nails.core.network.model.CancelDto
import ua.nails.core.network.model.ClientDto
import ua.nails.core.network.model.ClientMergeDto
import ua.nails.core.network.model.CompleteDto
import ua.nails.core.network.model.CreateAppointmentDto
import ua.nails.core.network.model.CreateClientDto
import ua.nails.core.network.model.MergeClientsDto
import ua.nails.core.network.model.UpdateClientDto
import ua.nails.core.network.model.DecisionDto
import ua.nails.core.network.model.ListDto
import ua.nails.core.network.model.MeDto
import ua.nails.core.network.model.PageDto
import ua.nails.core.network.model.RealtimeTokenDto
import ua.nails.core.network.model.LandingDto
import ua.nails.core.network.model.PortfolioItemDto
import ua.nails.core.network.model.PortfolioOrderDto
import ua.nails.core.network.model.StatsSummaryDto
import ua.nails.core.network.model.StaffDetailsDto
import ua.nails.core.network.model.TenantProfileDto
import ua.nails.core.network.model.UsageDto
import ua.nails.core.network.model.RescheduleDto
import ua.nails.core.network.model.ServiceDto
import ua.nails.core.network.model.StaffAvailabilityDto
import ua.nails.core.network.model.TenantShareDto
import ua.nails.core.network.model.TokenDto
import ua.nails.core.network.model.TokenRequestDto
import ua.nails.core.network.model.UpdateAppointmentDto

/**
 * Master API (`/api/v1`, architecture 7.4). Paths are relative to [NetworkConfig.baseUrl].
 *
 * Conventions for the endpoints of the next tasks: a PATCH takes `@Header(HEADER_IF_MATCH) version: Long`
 * (the `version` field of the last response), a POST that creates data from architecture 7.8 takes
 * `@Header(HEADER_IDEMPOTENCY_KEY) key: String`. The wire format lives in `model/Dtos.kt`, the mapping to
 * `:core:model` in `model/Mappers.kt`; screens see only `ApiResult` of model types (`MasterNetworkDataSource`).
 */
internal interface MasterApi {
    @POST("api/v1/auth/token")
    suspend fun issueToken(@Body body: TokenRequestDto): TokenDto

    @POST("api/v1/auth/logout")
    suspend fun logout()

    @GET("api/v1/me")
    suspend fun me(): MeDto

    /**
     * [from] and [to] are inclusive dates `YYYY-MM-DD` in the tenant time zone (at most 366 days); appointments that
     * start in the period, by start time. Empty [statuses] — any status; [staff] null — every visible master.
     */
    @GET("api/v1/appointments")
    suspend fun appointments(
        @Query("from") from: String,
        @Query("to") to: String,
        @Query("cursor") cursor: String? = null,
        @Query("status[]") statuses: List<String> = emptyList(),
        @Query("staff") staff: String? = null,
        @Query("per_page") perPage: Int? = null,
    ): PageDto<AppointmentDto>

    @GET("api/v1/appointments/{id}")
    suspend fun appointment(@Path("id") id: String): AppointmentDto

    /** Booking by the master (architecture 7.19); a new [key] per user action, the same one for a retry. */
    @POST("api/v1/appointments")
    suspend fun createAppointment(
        @Header(HEADER_IDEMPOTENCY_KEY) key: String,
        @Body body: CreateAppointmentDto,
    ): AppointmentDto

    @PATCH("api/v1/appointments/{id}")
    suspend fun updateAppointment(
        @Path("id") id: String,
        @Header(HEADER_IF_MATCH) version: Long,
        @Body body: UpdateAppointmentDto,
    ): AppointmentDto

    // Actions answer with the appointment after the action. If-Match is optional for them (architecture 7.19):
    // the app sends the version it shows, so a stale screen gets 412 instead of acting on data it has not seen.

    @POST("api/v1/appointments/{id}/confirm")
    suspend fun confirmAppointment(@Path("id") id: String, @Header(HEADER_IF_MATCH) version: Long?, @Body body: DecisionDto): AppointmentDto

    @POST("api/v1/appointments/{id}/decline")
    suspend fun declineAppointment(@Path("id") id: String, @Header(HEADER_IF_MATCH) version: Long?, @Body body: DecisionDto): AppointmentDto

    @POST("api/v1/appointments/{id}/cancel")
    suspend fun cancelAppointment(@Path("id") id: String, @Header(HEADER_IF_MATCH) version: Long?, @Body body: CancelDto): AppointmentDto

    @POST("api/v1/appointments/{id}/complete")
    suspend fun completeAppointment(@Path("id") id: String, @Header(HEADER_IF_MATCH) version: Long?, @Body body: CompleteDto): AppointmentDto

    @POST("api/v1/appointments/{id}/no-show")
    suspend fun markNoShow(@Path("id") id: String, @Header(HEADER_IF_MATCH) version: Long?): AppointmentDto

    @POST("api/v1/appointments/{id}/reschedule")
    suspend fun rescheduleAppointment(@Path("id") id: String, @Header(HEADER_IF_MATCH) version: Long?, @Body body: RescheduleDto): AppointmentDto

    /** All services of the tenant at once, inactive too (architecture 7.16). */
    @GET("api/v1/services")
    suspend fun services(): ListDto<ServiceDto>

    // Services, the catalog and per-master settings (architecture 7.16). Changes are for the owner only (403 for a
    // studio master).

    /** Active categories of the standard catalog with their active items, the whole list. */
    @GET("api/v1/catalog/services")
    suspend fun catalog(): ListDto<CatalogCategoryDto>

    @GET("api/v1/services/{id}")
    suspend fun service(@Path("id") id: String): ServiceDto

    /** No idempotency here (architecture 7.8): a retry after a lost answer may create a second service. */
    @POST("api/v1/services")
    suspend fun createService(@Body body: CreateServiceDto): ServiceDto

    /** Only the given fields change; the body is built by hand to send explicit nulls (`ServiceChanges.toJson`). */
    @PATCH("api/v1/services/{id}")
    suspend fun updateService(@Path("id") id: String, @Header(HEADER_IF_MATCH) version: Long, @Body body: JsonObject): ServiceDto

    /** 204; a part of a live combo — 409 `service_in_use` with `combos`. */
    @DELETE("api/v1/services/{id}")
    suspend fun deleteService(@Path("id") id: String)

    @PUT("api/v1/services/{id}/combo-items")
    suspend fun setComboItems(@Path("id") id: String, @Body body: ComboItemsDto): ServiceDto

    @PUT("api/v1/services/{id}/addons")
    suspend fun setServiceAddons(@Path("id") id: String, @Body body: AddonIdsDto): ServiceDto

    @PUT("api/v1/services/{id}/aliases")
    suspend fun setServiceAliases(@Path("id") id: String, @Body body: AliasesDto): ServiceDto

    /** Every live service as this master does it (the owner — anyone, a master — themselves). */
    @GET("api/v1/staff/{id}/services")
    suspend fun staffServices(@Path("id") staffId: String): ListDto<StaffServiceDto>

    /** The master's settings whole (owner only). */
    @PUT("api/v1/staff/{id}/services")
    suspend fun setStaffServices(@Path("id") staffId: String, @Body body: StaffServicesDto): ListDto<StaffServiceDto>

    // Schedule of a master (architecture 7.17): the owner — anyone's, a studio master — their own.

    /** The version in force and the later ones, by `valid_from`. */
    @GET("api/v1/staff/{id}/schedule/templates")
    suspend fun scheduleTemplates(@Path("id") staffId: String): ListDto<WeeklyTemplateDto>

    /** The template whole from `valid_from`; answers with the versions as after the change. */
    @PUT("api/v1/staff/{id}/schedule/templates")
    suspend fun setScheduleTemplate(@Path("id") staffId: String, @Body body: WeeklyTemplateBodyDto): ListDto<WeeklyTemplateDto>

    /** Exceptions touching [from]..[to] (at most 366 days), the whole list. */
    @GET("api/v1/staff/{id}/schedule/exceptions")
    suspend fun scheduleExceptions(
        @Path("id") staffId: String,
        @Query("from") from: String,
        @Query("to") to: String,
    ): ListDto<ScheduleExceptionDto>

    @POST("api/v1/staff/{id}/schedule/exceptions")
    suspend fun createScheduleException(@Path("id") staffId: String, @Body body: JsonObject): ScheduleExceptionDto

    @PATCH("api/v1/staff/{id}/schedule/exceptions/{exception}")
    suspend fun updateScheduleException(
        @Path("id") staffId: String,
        @Path("exception") id: String,
        @Header(HEADER_IF_MATCH) version: Long,
        @Body body: JsonObject,
    ): ScheduleExceptionDto

    /** 204. */
    @DELETE("api/v1/staff/{id}/schedule/exceptions/{exception}")
    suspend fun deleteScheduleException(@Path("id") staffId: String, @Path("exception") id: String)

    // Booking rules (architecture 7.18): shared by the studio, changes by the owner only.

    @GET("api/v1/booking-rules")
    suspend fun bookingRules(): BookingRulesDto

    /** Every field (`slot_step_minutes` even when null); no `If-Match` — a whole replacement. */
    @PUT("api/v1/booking-rules")
    suspend fun setBookingRules(@Body body: JsonObject): BookingRulesDto

    /** Periods in force and later ones, by `date_from`. */
    @GET("api/v1/booking-rules/periods")
    suspend fun bookingRulesPeriods(): ListDto<BookingRulesPeriodDto>

    @POST("api/v1/booking-rules/periods")
    suspend fun createBookingRulesPeriod(@Body body: JsonObject): BookingRulesPeriodDto

    @PATCH("api/v1/booking-rules/periods/{id}")
    suspend fun updateBookingRulesPeriod(@Path("id") id: String, @Header(HEADER_IF_MATCH) version: Long, @Body body: JsonObject): BookingRulesPeriodDto

    /** 204. */
    @DELETE("api/v1/booking-rules/periods/{id}")
    suspend fun deleteBookingRulesPeriod(@Path("id") id: String)

    /**
     * Without [query] — the visible clients by name in cursor pages; with [query] — one page of the best matches
     * (`next_cursor` is null). [blocked] = 1 — only the blacklist (architecture 7.20).
     */
    @GET("api/v1/clients")
    suspend fun clients(
        @Query("q") query: String?,
        @Query("per_page") perPage: Int? = null,
        @Query("blocked") blocked: Int? = null,
        @Query("cursor") cursor: String? = null,
    ): PageDto<ClientDto>

    @GET("api/v1/clients/{id}")
    suspend fun client(@Path("id") id: String): ClientDto

    /** A phone another client already has — 422 with `errors.phone`. No idempotency here (architecture 7.8). */
    @POST("api/v1/clients")
    suspend fun createClient(@Body body: CreateClientDto): ClientDto

    @PATCH("api/v1/clients/{id}")
    suspend fun updateClient(
        @Path("id") id: String,
        @Header(HEADER_IF_MATCH) version: Long,
        @Body body: UpdateClientDto,
    ): ClientDto

    /** Owner only (a studio master gets 403); a repeat only changes the reason. */
    @POST("api/v1/clients/{id}/block")
    suspend fun blockClient(@Path("id") id: String, @Body body: BlockClientDto): ClientDto

    @POST("api/v1/clients/{id}/unblock")
    suspend fun unblockClient(@Path("id") id: String): ClientDto

    /** Appointments of the client in any status, newest first; a studio master gets only their own. */
    @GET("api/v1/clients/{id}/history")
    suspend fun clientHistory(
        @Path("id") id: String,
        @Query("per_page") perPage: Int? = null,
        @Query("cursor") cursor: String? = null,
    ): PageDto<AppointmentDto>

    /** Owner only; refusals are 422 with `errors.from_client_id` / `errors.into_client_id`. */
    @POST("api/v1/clients/merge")
    suspend fun mergeClients(@Body body: MergeClientsDto): ClientMergeDto

    /** Owner only; a refusal is 422 with `errors.merge`. */
    @POST("api/v1/client-merges/{id}/revert")
    suspend fun revertClientMerge(@Path("id") id: String): ClientMergeDto

    /**
     * Free windows for the master (audience STAFF, architecture 6.8), at most 42 days. [staff] — a `staff_id`, `any`
     * (owner only) or null for the user themselves; [excludeAppointment] — a reschedule: that appointment does not take
     * its time, so its own window is free too (server since 2026-12-06).
     */
    @GET("api/v1/availability")
    suspend fun availability(
        @Query("service") service: String,
        @Query("addons[]") addons: List<String>,
        @Query("staff") staff: String?,
        @Query("from") from: String,
        @Query("to") to: String,
        @Query("exclude_appointment_id") excludeAppointment: String? = null,
    ): StaffAvailabilityDto

    /**
     * Expanded days of [from]..[to] (inclusive, at most 42 days) for every master the user may see: working time,
     * breaks and appointments (architecture 7.12). Without `staff` the owner gets all active masters.
     */
    @GET("api/v1/calendar")
    suspend fun calendar(
        @Query("from") from: String,
        @Query("to") to: String,
    ): CalendarDto

    /**
     * Free slots of every visible master for [from]..[to] (inclusive, at most 7 days) with whether the booking page
     * offers each one now (architecture 7.24). [service] (+ [addons]) — the reference service for every master;
     * without it every master has their shortest online one.
     */
    @GET("api/v1/calendar/slots")
    suspend fun calendarSlots(
        @Query("from") from: String,
        @Query("to") to: String,
        @Query("service") service: String? = null,
        @Query("addons[]") addons: List<String> = emptyList(),
    ): CalendarSlotsDto

    /** Links for «Поділитись» (architecture 7.4, 7.15): any member; not cached by the server. */
    @GET("api/v1/tenant/share")
    suspend fun tenantShare(): TenantShareDto

    /**
     * A Mercure subscriber token for one SSE connection (architecture 7.7, plan 1.4.7): 201, at most 1 hour, only the
     * topics the member may see. A disabled master or a suspended tenant gets 403 (`forbidden`, `tenant_suspended`).
     */
    @POST("api/v1/realtime/token")
    suspend fun realtimeToken(): RealtimeTokenDto

    // Profile, landing and portfolio (architecture 7.15, 7.23): any member reads, only the owner changes (403 for a
    // studio master).

    /** Masters of the tenant (architecture 7.21): the owner gets all, inactive too; a studio master — only themselves. */
    @GET("api/v1/staff")
    suspend fun staff(): ListDto<StaffDetailsDto>

    /** Owner only; the body is built by hand to send explicit nulls (`StaffChanges.toJson`). */
    @PATCH("api/v1/staff/{id}")
    suspend fun updateStaff(@Path("id") id: String, @Header(HEADER_IF_MATCH) version: Long, @Body body: JsonObject): StaffDetailsDto

    @GET("api/v1/tenant")
    suspend fun tenantProfile(): TenantProfileDto

    /** Only the given fields change; the body is built by hand to send explicit nulls (`TenantProfileChanges.toJson`). */
    @PATCH("api/v1/tenant")
    suspend fun updateTenantProfile(@Header(HEADER_IF_MATCH) version: Long, @Body body: JsonObject): TenantProfileDto

    @GET("api/v1/tenant/landing")
    suspend fun landing(): LandingDto

    /** The whole editable part of the draft (every key, texts as null); no `If-Match` — a whole replacement. */
    @PUT("api/v1/tenant/landing")
    suspend fun updateLanding(@Body body: JsonObject): LandingDto

    @POST("api/v1/tenant/landing/publish")
    suspend fun publishLanding(): LandingDto

    /** [slot] — `hero` or `avatar`; 201 with the draft, the photo `processing` for a few seconds. */
    @Multipart
    @POST("api/v1/tenant/landing/photos/{slot}")
    suspend fun setLandingPhoto(@Path("slot") slot: String, @Part photo: MultipartBody.Part): LandingDto

    @DELETE("api/v1/tenant/landing/photos/{slot}")
    suspend fun removeLandingPhoto(@Path("slot") slot: String): LandingDto

    /** All photos in the order of the page (at most 30, no pages). */
    @GET("api/v1/portfolio")
    suspend fun portfolio(): ListDto<PortfolioItemDto>

    /** The photo becomes the last one, `processing`; the 31st — 422 `photo`. */
    @Multipart
    @POST("api/v1/portfolio")
    suspend fun addPortfolioItem(@Part photo: MultipartBody.Part, @Part("caption") caption: RequestBody?): PortfolioItemDto

    @PATCH("api/v1/portfolio/{id}")
    suspend fun updatePortfolioItem(@Path("id") id: String, @Header(HEADER_IF_MATCH) version: Long, @Body body: JsonObject): PortfolioItemDto

    /** 204. */
    @DELETE("api/v1/portfolio/{id}")
    suspend fun deletePortfolioItem(@Path("id") id: String)

    /** Exactly every photo once, in the new order (otherwise 422 `ids`). */
    @PUT("api/v1/portfolio/order")
    suspend fun reorderPortfolio(@Body body: PortfolioOrderDto): ListDto<PortfolioItemDto>

    /**
     * Inclusive dates in the tenant time zone, at most 366 days (architecture 7.22). [staff] — one master (owner);
     * a studio master always gets their own statistics.
     */
    @GET("api/v1/stats/summary")
    suspend fun statsSummary(@Query("from") from: String, @Query("to") to: String, @Query("staff") staff: String?): StatsSummaryDto

    /** Credits for AI and SMS in percent (plan 1.5.1); the same for every member of the studio. */
    @GET("api/v1/usage")
    suspend fun usage(): UsageDto
}
