package ua.nails.feature.widget

import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Cached
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.Session
import ua.nails.core.model.SlotGrid
import ua.nails.core.model.StaffDay
import ua.nails.core.model.TenantUi
import ua.nails.core.model.TimeSpan
import ua.nails.core.model.daySummary
import ua.nails.core.model.freeTime
import ua.nails.core.model.slotGrid

/** What the widget shows; switched right in the widget and kept per widget (only this key is stored). */
enum class ScheduleWidgetMode(val key: String) {
    Today("today"),
    Tomorrow("tomorrow"),
    Week("week"),
    ;

    companion object {
        val Default = Today

        fun fromKey(key: String?): ScheduleWidgetMode = entries.firstOrNull { it.key == key } ?: Default
    }
}

/**
 * Content of the widget, built from the calendar cache of the app (the same one «Сьогодні» and «Тиждень» show
 * offline, architecture 10.7). It holds personal data (client names), so it exists only while someone is signed in.
 */
sealed interface ScheduleWidgetState {
    /** Nobody is signed in: «Увійдіть» and nothing else — no names, no times. */
    data object SignedOut : ScheduleWidgetState

    /**
     * «Сьогодні» or «Завтра»: the strip of the day (plan 1.4.13) — the day grid's tiles of every shown master — then
     * appointments (time, client, services) and free time of [date].
     */
    data class Day(
        val mode: ScheduleWidgetMode,
        val date: LocalDate,
        val today: LocalDate,
        val zone: ZoneId,
        val rows: List<DayRow>,
        /** One per shown master with anything that day; empty when the day is not loaded or wholly off. */
        val strips: List<DayStrip> = emptyList(),
        /**
         * Seats clients can book right now, from a fresh kept GET /calendar/slots that matches the cached day; null —
         * not known (none kept, older than [WIDGET_SLOTS_MAX_AGE] or for another version of the day): seats without states.
         */
        val openForClients: Int? = null,
        /** The day is in the cache; otherwise there is nothing to show yet. */
        val loaded: Boolean,
        /** No working time of the shown master(s) that day. */
        val dayOff: Boolean,
        /** When the shown data came from the server ("Оновлено о 14:32"). */
        val updatedAt: Instant?,
    ) : ScheduleWidgetState

    /** «Тиждень»: seven days from today with the number of appointments and how busy each day is. */
    data class Week(
        val today: LocalDate,
        val zone: ZoneId,
        val days: List<WeekDay>,
        /** The oldest load among the shown days, as the week screen says it. */
        val updatedAt: Instant?,
    ) : ScheduleWidgetState
}

/** The strip of one master's day: the tiles of the day screen's grid ([SlotGrid]), folded into rows by the widget. */
data class DayStrip(
    val staffId: String,
    /** Above the strip when the widget shows several masters (a studio owner without a schedule of their own). */
    val masterName: String?,
    val grid: SlotGrid,
)

sealed interface DayRow {
    val start: OffsetDateTime
    val end: OffsetDateTime

    data class Booked(
        val appointmentId: String,
        override val start: OffsetDateTime,
        override val end: OffsetDateTime,
        val clientName: String?,
        val services: List<String>,
        val status: AppointmentStatus,
        /** Already over: drawn in a quieter color. */
        val past: Boolean,
        /** Shown only when the widget shows several masters (a studio owner without a schedule of their own). */
        val masterName: String?,
    ) : DayRow

    data class Free(override val start: OffsetDateTime, override val end: OffsetDateTime) : DayRow
}

data class WeekDay(
    val date: LocalDate,
    val loaded: Boolean,
    val appointments: Int,
    val dayOff: Boolean,
    val workMinutes: Long,
    val bookedMinutes: Long,
) {
    /** Booked share of the working time, 0..1; null on a day off or a day not loaded. */
    val occupancy: Float?
        get() = if (!loaded || workMinutes <= 0) null else (bookedMinutes.toFloat() / workMinutes).coerceIn(0f, 1f)
}

/** Days the widget shows and keeps fresh: today and six more (one GET /calendar, one GET /calendar/slots). */
const val WIDGET_DAYS = 7L

/**
 * How long a kept GET /calendar/slots still tells which seats are open for clients: "open" moves with time (minimum
 * lead, compaction), and the widget reloads every [ScheduleWidgetWork.PERIOD] — two periods, so that a late run of
 * the background work does not blank the states. Older — the strip shows free seats without states.
 */
val WIDGET_SLOTS_MAX_AGE: Duration = Duration.ofMinutes(60)

/**
 * Builds the widget content from the [session] (null — signed out) and the cached calendar days. Pure, so the
 * states are unit-tested; [now] decides "today", past appointments and where free time starts.
 */
fun scheduleWidgetState(
    session: Session?,
    mode: ScheduleWidgetMode,
    cache: Map<LocalDate, Cached<CalendarDay>>,
    now: Instant,
    slots: Map<LocalDate, CalendarSlots> = emptyMap(),
): ScheduleWidgetState {
    if (session == null) return ScheduleWidgetState.SignedOut
    val zone = session.timeZone
    val today = now.atZone(zone).toLocalDate()
    val shown = ShownStaff(session.tenantUi)
    return when (mode) {
        ScheduleWidgetMode.Today, ScheduleWidgetMode.Tomorrow -> {
            val date = if (mode == ScheduleWidgetMode.Today) today else today.plusDays(1)
            val cached = cache[date]
            val staff = cached?.value?.let(shown::of).orEmpty()
            val kept = slots[date]
            val fresh = kept?.takeIf { cached != null && it.isFreshFor(cached.value, now) }
            val strips = staff.map { day ->
                val last = kept?.staff(day.staffId)
                val grid = day.slotGrid(
                    date = date,
                    zone = zone,
                    slots = fresh?.day(day.staffId, date),
                    now = now,
                    // The last known step and service even when the states are stale: the seats stay where they are.
                    stepMinutes = last?.days?.firstOrNull()?.stepMin,
                    serviceMinutes = last?.service?.durationMin,
                )
                DayStrip(day.staffId, if (shown.names(staff)) shown.nameOf(day.staffId) else null, grid)
            }.filterNot { it.grid.isEmpty }
            ScheduleWidgetState.Day(
                mode = mode,
                date = date,
                today = today,
                zone = zone,
                rows = shown.dayRows(staff, now, shown.names(staff)),
                strips = strips,
                openForClients = if (strips.isEmpty()) null else daySummary(staff, strips.map { it.grid }, now).openForClients,
                loaded = cached != null,
                dayOff = cached != null && staff.all { it.workIntervals.isEmpty() },
                updatedAt = cached?.fetchedAt,
            )
        }
        ScheduleWidgetMode.Week -> {
            val dates = (0 until WIDGET_DAYS).map { today.plusDays(it) }
            ScheduleWidgetState.Week(
                today = today,
                zone = zone,
                days = dates.map { date -> weekDay(date, cache[date]?.value?.let(shown::of)) },
                updatedAt = dates.mapNotNull { cache[it]?.fetchedAt }.minOrNull(),
            )
        }
    }
}

/**
 * Whose schedule the widget shows (ТЗ: a studio master sees only their own). The signed-in user's own schedule when
 * the day has it — solo, a studio master (the server sends them nothing else) and a studio owner who also works;
 * otherwise every master of the day (a studio owner without a schedule of their own), with names and without free
 * time, as «Сьогодні» shows «Усі».
 */
private class ShownStaff(private val tenant: TenantUi) {
    fun of(day: CalendarDay): List<StaffDay> =
        day.staff.firstOrNull { it.staffId == tenant.ownStaffId }?.let(::listOf) ?: day.staff

    fun names(staff: List<StaffDay>): Boolean = staff.size > 1

    fun nameOf(staffId: String): String? = tenant.staffName(staffId)
}

private fun ShownStaff.dayRows(staff: List<StaffDay>, now: Instant, withNames: Boolean): List<DayRow> {
    val booked = staff.flatMap { it.appointments }.map {
        DayRow.Booked(
            appointmentId = it.id,
            start = it.startsAt,
            end = it.endsAt,
            clientName = it.clientName,
            services = it.serviceNames,
            status = it.status,
            past = !it.endsAt.toInstant().isAfter(now),
            masterName = if (withNames) nameOf(it.staffId) else null,
        )
    }
    val free = staff.singleOrNull()?.freeTime(now).orEmpty().map { DayRow.Free(it.start, it.end) }
    return (booked + free).sortedWith(compareBy<DayRow>({ it.start.toInstant() }, { it is DayRow.Free }))
}

/**
 * The kept answer still says what clients see: it is for the same version of the calendar as the cached day (any
 * change of appointments, schedule or rules bumps it) and not older than [WIDGET_SLOTS_MAX_AGE].
 */
private fun CalendarSlots.isFreshFor(day: CalendarDay, now: Instant): Boolean =
    calendarVersion == day.calendarVersion && Duration.between(asOf.toInstant(), now) <= WIDGET_SLOTS_MAX_AGE

private fun weekDay(date: LocalDate, staff: List<StaffDay>?): WeekDay {
    if (staff == null) return WeekDay(date, loaded = false, appointments = 0, dayOff = false, workMinutes = 0, bookedMinutes = 0)
    val work = staff.flatMap { it.workIntervals }
    return WeekDay(
        date = date,
        loaded = true,
        appointments = staff.sumOf { it.appointments.size },
        dayOff = work.isEmpty(),
        workMinutes = work.sumOf { it.minutes() },
        // Appointment time inside the working time of its master: buffers and time outside the hours do not count.
        bookedMinutes = staff.sumOf { day ->
            day.appointments.sumOf { appointment ->
                day.workIntervals.sumOf { overlapMinutes(it, appointment.startsAt, appointment.endsAt) }
            }
        },
    )
}

private fun TimeSpan.minutes(): Long = Duration.between(start, end).toMinutes().coerceAtLeast(0)

private fun overlapMinutes(span: TimeSpan, start: OffsetDateTime, end: OffsetDateTime): Long {
    val from = maxOf(span.start.toInstant(), start.toInstant())
    val to = minOf(span.end.toInstant(), end.toInstant())
    return Duration.between(from, to).toMinutes().coerceAtLeast(0)
}
