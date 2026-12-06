package ua.nails.core.testing

import java.time.LocalDate
import kotlinx.coroutines.CompletableDeferred
import ua.nails.core.data.AppointmentsRepository
import ua.nails.core.data.AvailabilityRepository
import ua.nails.core.data.ClientsRepository
import ua.nails.core.data.ServicesRepository
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.ClientSummary
import ua.nails.core.model.Money
import ua.nails.core.model.NewAppointment
import ua.nails.core.model.Reschedule
import ua.nails.core.model.Service
import ua.nails.core.model.StaffAvailability
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

/**
 * Appointments "on the server" in memory. Every call is recorded; [nextFailure] fails the next change (create,
 * PATCH, action, reschedule) once; [pending] holds the next change until completed.
 */
class FakeAppointmentsRepository : AppointmentsRepository {
    val byId = mutableMapOf<String, Appointment>()
    var listFailure: ApiError? = null
    var detailFailure: ApiError? = null
    var nextFailure: ApiError? = null
    var pending: CompletableDeferred<Unit>? = null

    val listCalls = mutableListOf<ListCall>()
    val created = mutableListOf<Pair<NewAppointment, String>>()
    val actions = mutableListOf<Triple<String, AppointmentAction, Long?>>()
    val reschedules = mutableListOf<Triple<String, Reschedule, Long?>>()
    val notes = mutableListOf<Pair<String, String?>>()
    val finalPrices = mutableListOf<Pair<String, Long>>()

    /** What a successful create returns (by default: the request as a confirmed appointment with id "new"). */
    var onCreate: (NewAppointment) -> Appointment = { request ->
        Appointment(
            id = "new",
            status = AppointmentStatus.Confirmed,
            startsAt = request.start,
            endsAt = request.start.plusHours(1),
            clientName = null,
            clientPhone = null,
            items = emptyList(),
            totalPrice = null,
            clientComment = null,
            staffNote = request.staffNote,
            version = 1,
        )
    }

    data class ListCall(val from: LocalDate, val to: LocalDate, val statuses: Set<AppointmentStatus>, val staffId: String?)

    override suspend fun appointments(
        from: LocalDate,
        to: LocalDate,
        statuses: Set<AppointmentStatus>,
        staffId: String?,
    ): ApiResult<List<Appointment>> {
        listCalls += ListCall(from, to, statuses, staffId)
        listFailure?.let { return ApiResult.Failure(it) }
        return ApiResult.Success(
            byId.values
                .filter { a -> !a.startsAt.toLocalDate().isBefore(from) && !a.startsAt.toLocalDate().isAfter(to) }
                .filter { a -> statuses.isEmpty() || a.status in statuses }
                .filter { a -> staffId == null || a.staffId == staffId }
                .sortedBy { it.startsAt },
        )
    }

    override suspend fun appointment(id: String): ApiResult<Appointment> {
        detailFailure?.let { return ApiResult.Failure(it) }
        return byId[id]?.let { ApiResult.Success(it) } ?: ApiResult.Failure(ApiError.Http(404, null))
    }

    override suspend fun create(appointment: NewAppointment, idempotencyKey: String): ApiResult<Appointment> {
        created += appointment to idempotencyKey
        failOrWait()?.let { return it }
        val result = onCreate(appointment)
        byId[result.id] = result
        return ApiResult.Success(result)
    }

    override suspend fun updateStaffNote(id: String, version: Long, note: String?): ApiResult<Appointment> {
        notes += id to note
        failOrWait()?.let { return it }
        return change(id) { it.copy(staffNote = note?.ifBlank { null }) }
    }

    override suspend fun updateFinalPrice(id: String, version: Long, amountMinor: Long): ApiResult<Appointment> {
        finalPrices += id to amountMinor
        failOrWait()?.let { return it }
        return change(id) { it.copy(finalPrice = Money(amountMinor, "UAH")) }
    }

    override suspend fun act(id: String, action: AppointmentAction, version: Long?): ApiResult<Appointment> {
        actions += Triple(id, action, version)
        failOrWait()?.let { return it }
        return change(id) {
            it.copy(
                status = when (action) {
                    is AppointmentAction.Confirm -> AppointmentStatus.Confirmed
                    is AppointmentAction.Decline -> AppointmentStatus.Declined
                    is AppointmentAction.Cancel -> AppointmentStatus.Cancelled
                    is AppointmentAction.Complete -> AppointmentStatus.Completed
                    AppointmentAction.NoShow -> AppointmentStatus.NoShow
                },
            )
        }
    }

    override suspend fun reschedule(id: String, reschedule: Reschedule, version: Long?, previousDate: LocalDate?): ApiResult<Appointment> {
        reschedules += Triple(id, reschedule, version)
        failOrWait()?.let { return it }
        return change(id) { it.copy(startsAt = reschedule.start, endsAt = reschedule.start.plusHours(1)) }
    }

    private suspend fun failOrWait(): ApiResult.Failure? {
        pending?.let {
            pending = null
            it.await()
        }
        val failure = nextFailure ?: return null
        nextFailure = null
        return ApiResult.Failure(failure)
    }

    private fun change(id: String, update: (Appointment) -> Appointment): ApiResult<Appointment> {
        val current = byId[id] ?: return ApiResult.Failure(ApiError.Http(404, null))
        val next = update(current).copy(version = (current.version ?: 0) + 1)
        byId[id] = next
        return ApiResult.Success(next)
    }
}

class FakeServicesRepository(var services: List<Service> = emptyList()) : ServicesRepository {
    var failure: ApiError? = null
    var calls = 0

    override suspend fun services(): ApiResult<List<Service>> {
        calls++
        return failure?.let { ApiResult.Failure(it) } ?: ApiResult.Success(services)
    }
}

class FakeClientsRepository(var clients: List<ClientSummary> = emptyList()) : ClientsRepository {
    val queries = mutableListOf<String>()

    override suspend fun search(query: String, limit: Int): ApiResult<List<ClientSummary>> {
        queries += query
        return ApiResult.Success(clients.filter { it.displayName.contains(query, ignoreCase = true) }.take(limit))
    }
}

/** [answer] gives the windows for a request; [calls] records them. */
class FakeAvailabilityRepository(var answer: (Request) -> ApiResult<StaffAvailability>) : AvailabilityRepository {
    data class Request(val serviceId: String, val addonIds: List<String>, val staff: String?, val from: LocalDate, val to: LocalDate)

    val calls = mutableListOf<Request>()

    override suspend fun staffSlots(
        serviceId: String,
        addonIds: List<String>,
        staff: String?,
        from: LocalDate,
        to: LocalDate,
    ): ApiResult<StaffAvailability> {
        val request = Request(serviceId, addonIds, staff, from, to)
        calls += request
        return answer(request)
    }
}
