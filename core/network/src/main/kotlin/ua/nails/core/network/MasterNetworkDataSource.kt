package ua.nails.core.network

import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.temporal.ChronoUnit
import javax.inject.Inject
import kotlinx.serialization.json.Json
import ua.nails.core.model.Appointment
import ua.nails.core.model.Calendar
import ua.nails.core.model.Me
import ua.nails.core.network.model.TokenRequestDto
import ua.nails.core.network.model.toModel

/** Typed access to the master API; every call returns [ApiResult] instead of throwing. */
interface MasterNetworkDataSource {
    suspend fun issueToken(phone: String, code: String, deviceId: String, deviceName: String): ApiResult<IssuedToken>

    suspend fun logout(): ApiResult<Unit>

    suspend fun me(): ApiResult<Me>

    /** All appointments of the inclusive date range, following cursor pages. */
    suspend fun appointments(from: LocalDate, to: LocalDate): ApiResult<List<Appointment>>

    /** Calendar of the inclusive date range, at most [MAX_CALENDAR_DAYS] days (architecture 7.12). */
    suspend fun calendar(from: LocalDate, to: LocalDate): ApiResult<Calendar>

    companion object {
        /** Server limit of GET /calendar. */
        const val MAX_CALENDAR_DAYS = 42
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

    override suspend fun appointments(from: LocalDate, to: LocalDate): ApiResult<List<Appointment>> =
        apiCall(json) {
            val result = mutableListOf<Appointment>()
            var cursor: String? = null
            var pages = 0
            do {
                val page = api.appointments(from.toString(), to.toString(), cursor)
                page.data.mapTo(result) { it.toModel() }
                val next = page.meta?.nextCursor?.takeIf { it.isNotBlank() }
                check(next == null || next != cursor) { "Server repeated cursor $next" }
                cursor = next
                pages++
            } while (cursor != null && pages < MAX_PAGES)
            check(cursor == null) { "More than $MAX_PAGES pages of appointments for $from..$to" }
            result.sortedBy { it.startsAt }
        }

    override suspend fun calendar(from: LocalDate, to: LocalDate): ApiResult<Calendar> {
        require(!to.isBefore(from)) { "Empty range $from..$to" }
        require(ChronoUnit.DAYS.between(from, to) < MasterNetworkDataSource.MAX_CALENDAR_DAYS) {
            "GET /calendar allows at most ${MasterNetworkDataSource.MAX_CALENDAR_DAYS} days: $from..$to"
        }
        return apiCall(json) { api.calendar(from.toString(), to.toString()).toModel() }
    }

    private companion object {
        const val MAX_PAGES = 20
    }
}
