package ua.nails.core.network

import retrofit2.http.Body
import retrofit2.http.GET
import retrofit2.http.Header
import retrofit2.http.PATCH
import retrofit2.http.POST
import retrofit2.http.Path
import retrofit2.http.Query
import ua.nails.core.network.model.AppointmentDto
import ua.nails.core.network.model.BlockClientDto
import ua.nails.core.network.model.CalendarDto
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
import ua.nails.core.network.model.RescheduleDto
import ua.nails.core.network.model.ServiceDto
import ua.nails.core.network.model.StaffAvailabilityDto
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
     * (owner only) or null for the user themselves.
     */
    @GET("api/v1/availability")
    suspend fun availability(
        @Query("service") service: String,
        @Query("addons[]") addons: List<String>,
        @Query("staff") staff: String?,
        @Query("from") from: String,
        @Query("to") to: String,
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
}
