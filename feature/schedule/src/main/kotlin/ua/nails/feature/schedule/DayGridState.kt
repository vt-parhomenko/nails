package ua.nails.feature.schedule

import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.DaySummary
import ua.nails.core.model.OnlineBooking
import ua.nails.core.model.SlotGrid
import ua.nails.core.model.SlotService
import ua.nails.core.model.daySummary
import ua.nails.core.model.slotGrid
import ua.nails.core.ui.error.UserError

/**
 * The day grid of the shown masters (plan 1.4.13, architecture 10.23): one [MasterGrid] for solo, a studio master
 * or the owner's chip of one master; one per master, one under another, for the owner's «Усі».
 */
data class DayGrid(
    val masters: List<MasterGrid>,
    val summary: DaySummary,
    /** What is known about "open for clients" this day. */
    val slots: SlotsInfo,
    /** The reference service the master chose for every master; null — each one's shortest online service. */
    val chosenServiceId: String?,
) {
    /** One master shown. */
    val single: MasterGrid? get() = masters.singleOrNull()

    /** No working time and no appointments for every shown master. */
    val isEmpty: Boolean get() = masters.all { it.grid.isEmpty }
}

/** [onlineBooking] and [service] — from GET /calendar/slots; null while it is not known. */
data class MasterGrid(
    val staffId: String,
    val grid: SlotGrid,
    val onlineBooking: OnlineBooking?,
    val service: SlotService?,
)

sealed interface SlotsInfo {
    /** The first answer for this day is on its way. */
    data object Loading : SlotsInfo

    /** States of the server computed at [asOf]. */
    data class Known(val asOf: OffsetDateTime) : SlotsInfo

    /** No connection: the grid comes from the calendar cache, without "open for clients". */
    data object Offline : SlotsInfo

    data class Failed(val error: UserError) : SlotsInfo
}

/** Loading of GET /calendar/slots for one day; [offline] — it failed for want of a connection. */
data class SlotLoad(
    val inFlight: Boolean = false,
    val error: UserError? = null,
    val offline: Boolean = false,
)

/** What the grid keeps of the last answer of each master: its cells and seats stay the same while offline. */
data class KnownStep(val stepMin: Int?, val serviceMin: Int?)

/**
 * The grid of [day] for [staffFilter] (null — every master of the day) at [now], with the states of [slots] when known
 * (the answer for this date). Masters missing in [slots] or without a reference service get seats without states.
 */
fun buildDayGrid(
    day: CalendarDay,
    zone: ZoneId,
    staffFilter: String?,
    slots: CalendarSlots?,
    load: SlotLoad?,
    now: Instant,
    knownSteps: Map<String, KnownStep> = emptyMap(),
    chosenServiceId: String? = null,
): DayGrid {
    val shown = if (staffFilter == null) day.staff else day.staff.filter { it.staffId == staffFilter }
    val masters = shown.map { staffDay ->
        val staffSlots = slots?.staff(staffDay.staffId)
        // No reference service: nothing was computed, so no slots does not mean "nothing fits".
        val slotDay = staffSlots?.takeIf { it.service != null }?.days?.firstOrNull { it.date == day.date }
        val known = knownSteps[staffDay.staffId]
        MasterGrid(
            staffId = staffDay.staffId,
            grid = staffDay.slotGrid(
                date = day.date,
                zone = zone,
                slots = slotDay,
                now = now,
                stepMinutes = slotDay?.stepMin ?: known?.stepMin,
                serviceMinutes = staffSlots?.service?.durationMin ?: known?.serviceMin,
            ),
            onlineBooking = staffSlots?.onlineBooking,
            service = staffSlots?.service,
        )
    }
    val info = when {
        slots != null -> SlotsInfo.Known(slots.asOf)
        load?.offline == true -> SlotsInfo.Offline
        load?.error != null && !load.inFlight -> SlotsInfo.Failed(load.error)
        else -> SlotsInfo.Loading
    }
    return DayGrid(
        masters = masters,
        summary = daySummary(shown, masters.map { it.grid }, now),
        slots = info,
        chosenServiceId = chosenServiceId,
    )
}

/** The steps and service durations of [answer] for [date], to keep the grid's cells while offline. */
internal fun knownSteps(answer: CalendarSlots, date: LocalDate): Map<String, KnownStep> = answer.staff.mapNotNull { staff ->
    val day = staff.days.firstOrNull { it.date == date } ?: return@mapNotNull null
    if (staff.service == null) return@mapNotNull null
    staff.staffId to KnownStep(day.stepMin, staff.service?.durationMin)
}.toMap()
