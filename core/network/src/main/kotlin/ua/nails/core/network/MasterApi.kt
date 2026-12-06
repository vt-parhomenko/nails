package ua.nails.core.network

import retrofit2.http.Body
import retrofit2.http.GET
import retrofit2.http.POST
import retrofit2.http.Query
import ua.nails.core.network.model.AppointmentDto
import ua.nails.core.network.model.MeDto
import ua.nails.core.network.model.PageDto
import ua.nails.core.network.model.TokenDto
import ua.nails.core.network.model.TokenRequestDto

/** Master API v0 (`/api/v1`, plan task 1.1.8). Paths are relative to [NetworkConfig.baseUrl]. */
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
}
