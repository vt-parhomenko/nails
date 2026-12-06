package ua.nails.core.network

import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.temporal.ChronoUnit
import javax.inject.Inject
import kotlinx.serialization.json.Json
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Calendar
import ua.nails.core.model.ClientSummary
import ua.nails.core.model.Me
import ua.nails.core.model.NewAppointment
import ua.nails.core.model.Reschedule
import ua.nails.core.model.Service
import ua.nails.core.model.StaffAvailability
import ua.nails.core.network.model.CancelDto
import ua.nails.core.network.model.CompleteDto
import ua.nails.core.network.model.DecisionDto
import ua.nails.core.network.model.TokenRequestDto
import ua.nails.core.network.model.UpdateAppointmentDto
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

    /** Best matches of [query] (name, its everyday forms, phone digits), at most [limit]. */
    suspend fun searchClients(query: String, limit: Int): ApiResult<List<ClientSummary>>

    /**
     * Free windows for the master (audience STAFF), at most [MAX_CALENDAR_DAYS] days. [staff] — a `staff_id`,
     * [STAFF_ANY] (owner only) or null for the user themselves.
     */
    suspend fun staffAvailability(
        serviceId: String,
        addonIds: List<String>,
        staff: String?,
        from: LocalDate,
        to: LocalDate,
    ): ApiResult<StaffAvailability>

    /** Calendar of the inclusive date range, at most [MAX_CALENDAR_DAYS] days (architecture 7.12). */
    suspend fun calendar(from: LocalDate, to: LocalDate): ApiResult<Calendar>

    companion object {
        /** Server limit of GET /calendar and GET /availability. */
        const val MAX_CALENDAR_DAYS = 42

        /** Server limit of GET /appointments (inclusive days). */
        const val MAX_APPOINTMENT_DAYS = 366

        /** `staff=any` of GET /availability: any master who does the choice (studio owner). */
        const val STAFF_ANY = "any"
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

    override suspend fun searchClients(query: String, limit: Int): ApiResult<List<ClientSummary>> =
        apiCall(json) { api.clients(query.trim(), limit).data.mapNotNull { it.toSummaryOrNull() } }

    override suspend fun staffAvailability(
        serviceId: String,
        addonIds: List<String>,
        staff: String?,
        from: LocalDate,
        to: LocalDate,
    ): ApiResult<StaffAvailability> {
        require(!to.isBefore(from)) { "Empty range $from..$to" }
        require(ChronoUnit.DAYS.between(from, to) < MasterNetworkDataSource.MAX_CALENDAR_DAYS) {
            "GET /availability allows at most ${MasterNetworkDataSource.MAX_CALENDAR_DAYS} days: $from..$to"
        }
        return apiCall(json) { api.availability(serviceId, addonIds, staff, from.toString(), to.toString()).toModel() }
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

        /** Page size of GET /appointments: fewer round trips, the server allows up to 100. */
        const val PER_PAGE = 100
    }
}
