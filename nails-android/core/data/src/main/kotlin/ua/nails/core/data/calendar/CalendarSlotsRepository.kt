package ua.nails.core.data.calendar

import java.time.Clock
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import javax.inject.Inject
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.first
import ua.nails.core.data.SessionRepository
import ua.nails.core.datastore.CalendarSlotsStore
import ua.nails.core.datastore.StoredFreeSlot
import ua.nails.core.datastore.StoredSlotsDay
import ua.nails.core.datastore.StoredSlotsState
import ua.nails.core.datastore.StoredStaffSlotDay
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.FreeSlot
import ua.nails.core.model.NotOfferedReason
import ua.nails.core.model.OnlineBooking
import ua.nails.core.model.SlotService
import ua.nails.core.model.StaffSlotDay
import ua.nails.core.model.StaffSlots
import ua.nails.core.network.ApiResult
import ua.nails.core.network.MasterNetworkDataSource

/**
 * Free slots of the day grid with whether clients can book them now (GET /calendar/slots, plan 1.4.13, architecture
 * 7.24). The day screen always asks the server: "open for clients" is live state that depends on the moment, and
 * offline the grid is built from the calendar cache without it. Every change of appointments, schedule, rules or
 * services bumps `calendar_version`, so the screen re-reads both answers when they differ (and on `calendar.changed`).
 *
 * The last answers for the reference services (no [slots] `serviceId`) are also kept on the device, date by date,
 * for the home screen widget's strip of the day ([observeCached]): the widget draws only from caches. It shows their
 * states only while they are fresh and match the cached calendar day; the rules are never computed on the device.
 * Cleared with the account's data.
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

    /**
     * The kept answers of [from]..[to] of the current sign-in, one per date: each a [CalendarSlots] of that date only
     * (`from` = `to`). Dates never loaded are missing; signed out — nothing.
     */
    fun observeCached(from: LocalDate, to: LocalDate): Flow<Map<LocalDate, CalendarSlots>>
}

internal class CachedCalendarSlotsRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
    private val store: CalendarSlotsStore,
    private val sessions: SessionRepository,
    private val clock: Clock,
) : CalendarSlotsRepository {
    override suspend fun slots(from: LocalDate, to: LocalDate, serviceId: String?, addonIds: List<String>): ApiResult<CalendarSlots> {
        val owner = sessions.session.first()?.key
        val result = network.calendarSlots(from, to, serviceId, addonIds)
        // Only the reference services: the widget does not know «Інша послуга». A late answer after sign-out or
        // another sign-in is not kept for the wrong account.
        if (result is ApiResult.Success && serviceId == null && addonIds.isEmpty() && owner != null &&
            sessions.session.first()?.key == owner
        ) {
            val answer = result.value
            store.update { state -> state.merged(owner, answer, LocalDate.now(clock.withZone(answer.timeZone))) }
        }
        return result
    }

    override fun observeCached(from: LocalDate, to: LocalDate): Flow<Map<LocalDate, CalendarSlots>> =
        combine(store.state, sessions.session) { state, session ->
            if (session == null || state.owner != session.key) {
                emptyMap()
            } else {
                state.days
                    .mapNotNull { stored -> runCatching { stored.toModel() }.getOrNull() }
                    .filter { it.from in from..to }
                    .associateBy { it.from }
            }
        }.distinctUntilChanged()
}

/** Kept around today: yesterday (a widget not redrawn yet after midnight) and two weeks ahead. */
private const val KEEP_DAYS_BEFORE = 1L
private const val KEEP_DAYS_AFTER = 14L

/** [answer]'s dates replace the stored ones; another account's answers go; only dates around [today] stay. */
private fun StoredSlotsState.merged(owner: String, answer: CalendarSlots, today: LocalDate): StoredSlotsState {
    val answered = generateSequence(answer.from) { it.plusDays(1) }.takeWhile { !it.isAfter(answer.to) }.toList()
    val kept = if (this.owner == owner) days.filter { LocalDate.parse(it.date) !in answer.from..answer.to } else emptyList()
    val keep = today.minusDays(KEEP_DAYS_BEFORE)..today.plusDays(KEEP_DAYS_AFTER)
    val fresh = answered.map { date -> answer.storedDay(date) }
    return StoredSlotsState(
        owner = owner,
        days = (kept + fresh).filter { LocalDate.parse(it.date) in keep }.sortedBy { it.date },
    )
}

private fun CalendarSlots.storedDay(date: LocalDate) = StoredSlotsDay(
    date = date.toString(),
    timeZone = timeZone.id,
    calendarVersion = calendarVersion,
    asOf = asOf.toString(),
    staff = staff.map { master ->
        val day = master.days.firstOrNull { it.date == date }
        StoredStaffSlotDay(
            staffId = master.staffId,
            onlineBooking = master.onlineBooking.apiValue,
            serviceId = master.service?.id,
            serviceName = master.service?.name,
            serviceDurationMin = master.service?.durationMin,
            hasDay = day != null,
            stepMin = day?.stepMin,
            slots = day?.slots.orEmpty().map { StoredFreeSlot(it.start.toString(), it.end.toString(), it.offered, it.notOfferedReason?.apiValue) },
        )
    },
)

private fun StoredSlotsDay.toModel(): CalendarSlots {
    val date = LocalDate.parse(date)
    return CalendarSlots(
        from = date,
        to = date,
        timeZone = ZoneId.of(timeZone),
        calendarVersion = calendarVersion,
        asOf = OffsetDateTime.parse(asOf),
        serviceId = null,
        addonIds = emptyList(),
        staff = staff.map { master ->
            val serviceId = master.serviceId
            val serviceName = master.serviceName
            val duration = master.serviceDurationMin
            StaffSlots(
                staffId = master.staffId,
                onlineBooking = OnlineBooking.fromApi(master.onlineBooking),
                service = if (serviceId != null && serviceName != null && duration != null) SlotService(serviceId, serviceName, duration) else null,
                days = if (!master.hasDay) {
                    emptyList()
                } else {
                    listOf(
                        StaffSlotDay(
                            date = date,
                            stepMin = master.stepMin,
                            slots = master.slots.map {
                                FreeSlot(OffsetDateTime.parse(it.start), OffsetDateTime.parse(it.end), it.offered, NotOfferedReason.fromApi(it.reason))
                            },
                        ),
                    )
                },
            )
        },
    )
}
