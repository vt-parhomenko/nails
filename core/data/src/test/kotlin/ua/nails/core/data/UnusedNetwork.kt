package ua.nails.core.data

import java.time.LocalDate
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Calendar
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
import ua.nails.core.network.ApiResult
import ua.nails.core.network.IssuedToken
import ua.nails.core.network.MasterNetworkDataSource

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
    ): ApiResult<StaffAvailability> = error("not used")

    override suspend fun calendar(from: LocalDate, to: LocalDate): ApiResult<Calendar> = error("not used")
}
