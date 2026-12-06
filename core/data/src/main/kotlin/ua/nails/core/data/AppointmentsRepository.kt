package ua.nails.core.data

import java.time.LocalDate
import javax.inject.Inject
import ua.nails.core.model.Appointment
import ua.nails.core.network.ApiResult
import ua.nails.core.network.MasterNetworkDataSource

/**
 * Online appointments list (GET /appointments; the "Записи" screen of plan 1.4.2). Online only: the day and week
 * views read the cached calendar ([ua.nails.core.data.calendar.CalendarRepository], architecture 10.7).
 */
interface AppointmentsRepository {
    /** Appointments of one day in the tenant time zone, sorted by start time. */
    suspend fun appointmentsForDay(date: LocalDate): ApiResult<List<Appointment>>
}

internal class OnlineAppointmentsRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
) : AppointmentsRepository {
    override suspend fun appointmentsForDay(date: LocalDate): ApiResult<List<Appointment>> =
        network.appointments(from = date, to = date)
}
