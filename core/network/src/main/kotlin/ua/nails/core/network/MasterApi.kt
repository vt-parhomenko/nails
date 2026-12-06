package ua.nails.core.network

import retrofit2.http.Body
import retrofit2.http.GET
import retrofit2.http.POST
import retrofit2.http.Query
import ua.nails.core.network.model.AppointmentDto
import ua.nails.core.network.model.CalendarDto
import ua.nails.core.network.model.MeDto
import ua.nails.core.network.model.PageDto
import ua.nails.core.network.model.TokenDto
import ua.nails.core.network.model.TokenRequestDto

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

    /** [from] and [to] are inclusive dates `YYYY-MM-DD` in the tenant time zone. */
    @GET("api/v1/appointments")
    suspend fun appointments(
        @Query("from") from: String,
        @Query("to") to: String,
        @Query("cursor") cursor: String? = null,
    ): PageDto<AppointmentDto>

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
