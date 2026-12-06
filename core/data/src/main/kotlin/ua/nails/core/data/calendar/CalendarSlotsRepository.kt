package ua.nails.core.data.calendar

import java.time.LocalDate
import javax.inject.Inject
import ua.nails.core.model.CalendarSlots
import ua.nails.core.network.ApiResult
import ua.nails.core.network.MasterNetworkDataSource

/**
 * Free slots of the day grid with whether clients can book them now (GET /calendar/slots, plan 1.4.13, architecture
 * 7.24). Online only and never stored: "open for clients" is live state that depends on the moment; the grid is built
 * from the calendar cache without it while offline. Every change of appointments, schedule, rules or services bumps
 * `calendar_version`, so the screen re-reads both answers when they differ (and on `calendar.changed`).
 */
interface CalendarSlotsRepository {
    /**
     * [from]..[to] — at most [MasterNetworkDataSource.MAX_SLOT_DAYS] days; [serviceId] (+ [addonIds]) — one reference
     * service for every master, null — each master's shortest online service.
     */
    suspend fun slots(
        from: LocalDate,
        to: LocalDate,
        serviceId: String? = null,
        addonIds: List<String> = emptyList(),
    ): ApiResult<CalendarSlots>
}

internal class OnlineCalendarSlotsRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
) : CalendarSlotsRepository {
    override suspend fun slots(from: LocalDate, to: LocalDate, serviceId: String?, addonIds: List<String>): ApiResult<CalendarSlots> =
        network.calendarSlots(from, to, serviceId, addonIds)
}
