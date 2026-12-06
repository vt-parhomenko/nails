package ua.nails.core.model

import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import kotlin.math.min
import kotlin.math.roundToLong

/**
 * The day of one master as a grid of tiles, "like tickets in a cinema" (plan 1.4.13, architecture 10.23): tiles in
 * time order fill rows of equal cells, like text. A moment a client could start at is one cell — a seat with its
 * time; an appointment (with its buffers), a break and time off take as many cells as their length in grid steps,
 * at least one, so free seats between appointments ("holes") show at once. Seats come from GET /calendar/slots when
 * known ([hasSlotStates]), otherwise they are cut from the free time of the calendar with the last known step.
 */
data class SlotGrid(
    val staffId: String,
    val tiles: List<GridTile>,
    /** Minutes of one cell: the grid step of the day within [MIN_CELL_MINUTES]..[MAX_CELL_MINUTES]. */
    val cellMinutes: Int,
    /** No working time that day (a day off or no schedule); appointments may still be there. */
    val isDayOff: Boolean,
    /** The server's free slots are known: seats tell whether clients can book them now. */
    val hasSlotStates: Boolean,
) {
    /** Nothing at all that day: no working time and no appointments. */
    val isEmpty: Boolean get() = tiles.isEmpty()

    /**
     * The tiles folded into rows of [columns] cells, like words into lines: a tile that does not fit into the rest of
     * a row starts the next one (the rest stays empty), a tile longer than a row takes the whole row. Every appointment
     * stays one tile with its name once.
     */
    fun rows(columns: Int): List<List<GridSegment>> {
        require(columns > 0) { "columns must be positive: $columns" }
        val rows = mutableListOf<List<GridSegment>>()
        var row = mutableListOf<GridSegment>()
        var used = 0
        for (tile in tiles) {
            val cells = min(tile.cells, columns)
            if (used + cells > columns) {
                rows += row
                row = mutableListOf()
                used = 0
            }
            row += GridSegment(tile, cells)
            used += cells
        }
        if (row.isNotEmpty()) rows += row
        return rows
    }

    companion object {
        const val MIN_CELL_MINUTES = 15
        const val MAX_CELL_MINUTES = 60

        /** A cell when the step of the day is not known yet (offline before the first answer of the server). */
        const val DEFAULT_CELL_MINUTES = 30

        /** Time off of any length takes at most this many cells: hours of nothing are not worth rows of tiles. */
        const val MAX_OFF_CELLS = 2
    }
}

/** [tile] in a row, [cells] wide (at most the row). */
data class GridSegment(val tile: GridTile, val cells: Int)

/** A stretch [start]–[end] of the day grid that takes [cells] cells. */
sealed interface GridTile {
    val start: OffsetDateTime
    val end: OffsetDateTime
    val cells: Int

    /** An appointment; [start]–[end] include its buffers, its own times are in [appointment]. */
    data class Booked(
        val appointment: CalendarAppointment,
        val phase: Phase,
        /** Not (wholly) within the working time of the day: booked outside the schedule. */
        val outsideHours: Boolean,
        override val start: OffsetDateTime,
        override val end: OffsetDateTime,
        override val cells: Int,
    ) : GridTile

    data class Break(override val start: OffsetDateTime, override val end: OffsetDateTime, override val cells: Int) : GridTile

    /** Not working (no working interval, not a break) between working intervals or next to an appointment outside them. */
    data class Off(override val start: OffsetDateTime, override val end: OffsetDateTime, override val cells: Int) : GridTile

    /**
     * A moment the reference service could start: always one cell. [end] is the next seat or the end of the free time
     * (seats of the server may overlap; a seat shows only where it starts).
     */
    data class Seat(
        override val start: OffsetDateTime,
        override val end: OffsetDateTime,
        val state: SeatState,
        /** Why clients do not see it yet; only for [SeatState.NotOpen]. */
        val reason: NotOfferedReason? = null,
    ) : GridTile {
        override val cells: Int get() = 1
    }

    /** Free time where no start fits (shorter than the service); [past] — it is over. */
    data class Gap(
        override val start: OffsetDateTime,
        override val end: OffsetDateTime,
        val past: Boolean,
        override val cells: Int = 1,
    ) : GridTile
}

enum class SeatState {
    /** The booking page offers it right now. */
    Open,

    /** Free, but clients do not see it yet ([GridTile.Seat.reason]). */
    NotOpen,

    /** Its start is over. */
    Past,

    /** Free; whether clients see it is not known (offline, or the server did not answer). */
    Unknown,
}

/**
 * The grid of this master's day [date] in [zone] (plan 1.4.13). [slots] — the master's day of GET /calendar/slots
 * (null — not known: seats are cut from the free time every [stepMinutes] while [serviceMinutes] fits, without states);
 * [stepMinutes] — the grid step of the day (null — [SlotGrid.DEFAULT_CELL_MINUTES]). Everything stays within the date:
 * nothing crosses midnight.
 */
fun StaffDay.slotGrid(
    date: LocalDate,
    zone: ZoneId,
    slots: StaffSlotDay?,
    now: Instant,
    stepMinutes: Int? = slots?.stepMin,
    serviceMinutes: Int? = null,
): SlotGrid {
    val step = (stepMinutes ?: SlotGrid.DEFAULT_CELL_MINUTES).coerceAtLeast(1)
    val cell = step.coerceIn(SlotGrid.MIN_CELL_MINUTES, SlotGrid.MAX_CELL_MINUTES)
    val dayStart = date.atStartOfDay(zone).toInstant()
    val dayEnd = date.plusDays(1).atStartOfDay(zone).toInstant()
    fun clip(moment: Instant): Instant = moment.coerceIn(dayStart, dayEnd)
    fun span(from: OffsetDateTime, to: OffsetDateTime) = Stretch(clip(from.toInstant()), clip(to.toInstant()))

    val work = workIntervals.map { span(it.start, it.end) }.filter { it.isNotEmpty }.sortedBy { it.from }
    val breaks = breaks.map { span(it.start, it.end) }.filter { it.isNotEmpty }
    val busy = appointments
        .sortedWith(compareBy({ it.startsAt.toInstant() }, { it.id }))
        .map { appointment ->
            Busy(
                appointment = appointment,
                own = span(appointment.startsAt, appointment.endsAt),
                withBuffers = span(
                    appointment.startsAt.minusMinutes(appointment.bufferBeforeMin.toLong()),
                    appointment.endsAt.plusMinutes(appointment.bufferAfterMin.toLong()),
                ),
            )
        }
        .filter { it.own.isNotEmpty }
    val dayOff = work.isEmpty()
    val rangeStart = (work.map { it.from } + busy.map { it.own.from }).minOrNull()
        ?: return SlotGrid(staffId, emptyList(), cell, isDayOff = dayOff, hasSlotStates = slots != null)
    val rangeEnd = (work.map { it.to } + busy.map { it.own.to }).max()

    val points = sortedSetOf(rangeStart, rangeEnd)
    (work + breaks + busy.flatMap { listOf(it.own, it.withBuffers) }).forEach { stretch ->
        listOf(stretch.from, stretch.to).filterTo(points) { it > rangeStart && it < rangeEnd }
    }
    val pieces = mutableListOf<Piece>()
    points.zipWithNext().forEach { (from, to) ->
        val middle = from.plusMillis(Duration.between(from, to).toMillis() / 2)
        val owner = busy.firstOrNull { middle in it.own } ?: busy.firstOrNull { middle in it.withBuffers }
        val kind = when {
            owner != null -> PieceKind.Booked
            breaks.any { middle in it } -> PieceKind.Break
            work.any { middle in it } -> PieceKind.Free
            else -> PieceKind.Off
        }
        val last = pieces.lastOrNull()
        if (last != null && last.kind == kind && last.owner == owner) {
            pieces[pieces.lastIndex] = last.copy(to = to)
        } else {
            pieces += Piece(kind, owner, from, to)
        }
    }

    fun at(moment: Instant): OffsetDateTime = OffsetDateTime.ofInstant(moment, zone)
    fun cellsOf(from: Instant, to: Instant): Int =
        (Duration.between(from, to).toMinutes().toDouble() / cell).roundToLong().toInt().coerceAtLeast(1)

    val tiles = mutableListOf<GridTile>()
    for (piece in pieces) {
        when (piece.kind) {
            PieceKind.Booked -> {
                val owner = requireNotNull(piece.owner)
                tiles += GridTile.Booked(
                    appointment = owner.appointment,
                    phase = owner.appointment.phaseAt(now),
                    outsideHours = work.none { owner.own.from >= it.from && owner.own.to <= it.to },
                    start = at(piece.from),
                    end = at(piece.to),
                    cells = cellsOf(piece.from, piece.to),
                )
            }
            PieceKind.Break -> tiles += GridTile.Break(at(piece.from), at(piece.to), cellsOf(piece.from, piece.to))
            PieceKind.Off -> tiles += GridTile.Off(at(piece.from), at(piece.to), min(cellsOf(piece.from, piece.to), SlotGrid.MAX_OFF_CELLS))
            PieceKind.Free -> tiles += seats(Stretch(piece.from, piece.to), slots, now, step, serviceMinutes ?: step, ::at)
        }
    }
    return SlotGrid(staffId, tiles, cell, isDayOff = dayOff, hasSlotStates = slots != null)
}

/**
 * Seats of one stretch of free time: the server's starts in it, or — without them — a start every [step] minutes
 * while [duration] fits (the server's windows also start again at the end of each appointment). Free time where no
 * start fits is a gap.
 */
private fun seats(
    free: Stretch,
    slots: StaffSlotDay?,
    now: Instant,
    step: Int,
    duration: Int,
    at: (Instant) -> OffsetDateTime,
): List<GridTile> {
    fun gap(from: Instant, to: Instant) = GridTile.Gap(at(from), at(to), past = !to.isAfter(now))
    val starts: List<Pair<Instant, FreeSlot?>> = if (slots != null) {
        slots.slots
            .filter { it.start.toInstant() in free }
            .distinctBy { it.start.toInstant() }
            .sortedBy { it.start.toInstant() }
            .map { it.start.toInstant() to it }
    } else {
        generateSequence(free.from) { it.plus(Duration.ofMinutes(step.toLong())) }
            .takeWhile { !it.plus(Duration.ofMinutes(duration.toLong())).isAfter(free.to) }
            .map { it to null }
            .toList()
    }
    if (starts.isEmpty()) return listOf(gap(free.from, free.to))
    val result = mutableListOf<GridTile>()
    val lead = Duration.between(free.from, starts.first().first)
    if (lead >= MIN_GAP) result += gap(free.from, starts.first().first)
    starts.forEachIndexed { index, (start, slot) ->
        val end = starts.getOrNull(index + 1)?.first ?: free.to
        val (state, reason) = when {
            start.isBefore(now) -> SeatState.Past to null
            slots == null -> SeatState.Unknown to null
            slot == null -> SeatState.Unknown to null
            slot.offered -> SeatState.Open to null
            slot.notOfferedReason == NotOfferedReason.Past -> SeatState.Past to null
            else -> SeatState.NotOpen to (slot.notOfferedReason ?: NotOfferedReason.Unknown)
        }
        result += GridTile.Seat(at(start), at(end), state, reason)
    }
    return result
}

/** A shorter piece of free time before the first start is not worth a tile (a stale answer of the server). */
private val MIN_GAP: Duration = Duration.ofMinutes(5)

private data class Stretch(val from: Instant, val to: Instant) {
    val isNotEmpty: Boolean get() = from.isBefore(to)

    operator fun contains(moment: Instant): Boolean = !moment.isBefore(from) && moment.isBefore(to)
}

private data class Busy(val appointment: CalendarAppointment, val own: Stretch, val withBuffers: Stretch)

private enum class PieceKind { Booked, Break, Free, Off }

private data class Piece(val kind: PieceKind, val owner: Busy?, val from: Instant, val to: Instant)

/** What the top of the day grid says (plan 1.4.13): the day of the shown masters at a glance. */
data class DaySummary(
    /** Appointments of the day, past ones too. */
    val appointments: Int,
    /** Free working time from now on ([freeTime]): what is still free today, the whole free time of a later day. */
    val freeMinutes: Long,
    /** The first free time from now on, and whose it is. */
    val nearestFree: TimeSpan?,
    val nearestFreeStaffId: String?,
    /** Breaks of the day when one master is shown. */
    val breaks: List<TimeSpan>,
    /** Seats clients can book right now; null — not known (no answer of the server for every shown master). */
    val openForClients: Int?,
)

/** The summary of [days] (the shown masters) and their [grids] at [now]. */
fun daySummary(days: List<StaffDay>, grids: List<SlotGrid>, now: Instant): DaySummary {
    val free = days.flatMap { day -> day.freeTime(now).map { day.staffId to it } }
    val nearest = free.minByOrNull { (_, span) -> span.start.toInstant() }
    return DaySummary(
        appointments = days.sumOf { it.appointments.size },
        freeMinutes = free.sumOf { (_, span) -> Duration.between(span.start, span.end).toMinutes() },
        nearestFree = nearest?.second,
        nearestFreeStaffId = nearest?.first,
        breaks = days.singleOrNull()?.breaks.orEmpty(),
        openForClients = if (grids.isNotEmpty() && grids.all { it.hasSlotStates }) {
            grids.sumOf { grid -> grid.tiles.count { it is GridTile.Seat && it.state == SeatState.Open } }
        } else {
            null
        },
    )
}
