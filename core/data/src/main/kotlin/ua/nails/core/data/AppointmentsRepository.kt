package ua.nails.core.data

import java.time.LocalDate
import javax.inject.Inject
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch
import ua.nails.core.data.calendar.CalendarRepository
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.NewAppointment
import ua.nails.core.model.Reschedule
import ua.nails.core.network.ApiResult
import ua.nails.core.network.MasterNetworkDataSource

/**
 * Appointments online (architecture 7.19, 10.7): "Записи", the details and the appointment form. Only the day and
 * week views have a local cache ([CalendarRepository]); after every successful change this repository re-reads
 * the cached days the change touched (old and new date), so those views never show the appointment as it was.
 */
interface AppointmentsRepository {
    /**
     * Appointments that start in [from]..[to] (inclusive, at most
     * [MasterNetworkDataSource.MAX_APPOINTMENT_DAYS] days), by start time. Empty [statuses] — any status.
     */
    suspend fun appointments(
        from: LocalDate,
        to: LocalDate,
        statuses: Set<AppointmentStatus> = emptySet(),
        staffId: String? = null,
    ): ApiResult<List<Appointment>>

    suspend fun appointment(id: String): ApiResult<Appointment>

    /** [idempotencyKey] — new per user action, the same one for a retry of that action (architecture 7.8). */
    suspend fun create(appointment: NewAppointment, idempotencyKey: String): ApiResult<Appointment>

    suspend fun updateStaffNote(id: String, version: Long, note: String?): ApiResult<Appointment>

    suspend fun updateFinalPrice(id: String, version: Long, amountMinor: Long): ApiResult<Appointment>

    suspend fun act(id: String, action: AppointmentAction, version: Long?): ApiResult<Appointment>

    /** [previousDate] — the day the appointment was on, so the cached day loses it at once. */
    suspend fun reschedule(id: String, reschedule: Reschedule, version: Long?, previousDate: LocalDate?): ApiResult<Appointment>
}

internal class OnlineAppointmentsRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
    private val calendar: CalendarRepository,
    @ApplicationScope private val scope: CoroutineScope,
) : AppointmentsRepository {

    override suspend fun appointments(
        from: LocalDate,
        to: LocalDate,
        statuses: Set<AppointmentStatus>,
        staffId: String?,
    ): ApiResult<List<Appointment>> = network.appointments(from, to, statuses, staffId)

    override suspend fun appointment(id: String): ApiResult<Appointment> = network.appointment(id)

    override suspend fun create(appointment: NewAppointment, idempotencyKey: String): ApiResult<Appointment> =
        network.createAppointment(appointment, idempotencyKey).alsoRefresh()

    override suspend fun updateStaffNote(id: String, version: Long, note: String?): ApiResult<Appointment> =
        // The note is not in the calendar: nothing cached changes.
        network.updateStaffNote(id, version, note)

    override suspend fun updateFinalPrice(id: String, version: Long, amountMinor: Long): ApiResult<Appointment> =
        network.updateFinalPrice(id, version, amountMinor)

    override suspend fun act(id: String, action: AppointmentAction, version: Long?): ApiResult<Appointment> =
        network.appointmentAction(id, action, version).alsoRefresh()

    override suspend fun reschedule(
        id: String,
        reschedule: Reschedule,
        version: Long?,
        previousDate: LocalDate?,
    ): ApiResult<Appointment> = network.reschedule(id, reschedule, version).alsoRefresh(previousDate)

    /** Re-reads the cached days in the background: the caller gets the result at once, a failure changes nothing. */
    private fun ApiResult<Appointment>.alsoRefresh(previousDate: LocalDate? = null): ApiResult<Appointment> {
        if (this is ApiResult.Success) {
            val dates = setOfNotNull(value.startsAt.toLocalDate(), previousDate)
            scope.launch { dates.forEach { calendar.refresh(it, it) } }
        }
        return this
    }
}
