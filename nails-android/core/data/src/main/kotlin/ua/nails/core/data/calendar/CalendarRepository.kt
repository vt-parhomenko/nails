package ua.nails.core.data.calendar

import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import javax.inject.Inject
import javax.inject.Singleton
import kotlin.coroutines.cancellation.CancellationException
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.map
import ua.nails.core.database.CachedCalendarDay
import ua.nails.core.database.CalendarAppointmentEntity
import ua.nails.core.database.CalendarCacheDao
import ua.nails.core.database.CalendarDayEntity
import ua.nails.core.database.CalendarDayRows
import ua.nails.core.database.IntervalEntity
import ua.nails.core.database.IntervalKind
import ua.nails.core.database.StaffDayEntity
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Cached
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.StaffDay
import ua.nails.core.model.TimeSpan
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.MasterNetworkDataSource

/**
 * Calendar of "Сьогодні" and "Тиждень" (architecture 10.7), the only data with a local cache: the screen shows the
 * last loaded days at once and without a network, and reloads them online. Every other repository is online only.
 */
interface CalendarRepository {
    /** Cached days of [from]..[to], updated after every refresh. Days never loaded are absent. */
    fun observeCached(from: LocalDate, to: LocalDate): Flow<Map<LocalDate, Cached<CalendarDay>>>

    /** The cached block of one appointment (null when not cached): details show it while offline. */
    fun observeCachedAppointment(id: String): Flow<CalendarAppointment?>

    /**
     * Loads [from]..[to] (at most [MasterNetworkDataSource.MAX_CALENDAR_DAYS] days) from GET /calendar and
     * replaces these days in the cache, so changes and deletions appear. On failure the cache stays as it was.
     */
    suspend fun refresh(from: LocalDate, to: LocalDate): ApiResult<Unit>
}

@Singleton
internal class OfflineFirstCalendarRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
    private val dao: CalendarCacheDao,
    private val clock: Clock,
) : CalendarRepository {

    override fun observeCached(from: LocalDate, to: LocalDate): Flow<Map<LocalDate, Cached<CalendarDay>>> =
        dao.observeDays(from.toString(), to.toString()).map { rows ->
            rows.mapNotNull { it.toModelOrNull() }.associateBy { it.value.date }
        }

    override fun observeCachedAppointment(id: String): Flow<CalendarAppointment?> =
        dao.observeAppointment(id).map { row -> row?.let { runCatching { it.toModel() }.getOrNull() } }

    override suspend fun refresh(from: LocalDate, to: LocalDate): ApiResult<Unit> {
        val calendar = when (val result = network.calendar(from, to)) {
            is ApiResult.Failure -> return result
            is ApiResult.Success -> result.value
        }
        val fetchedAt = clock.millis()
        val today = LocalDate.now(clock.withZone(calendar.timeZone))
        val days = calendar.days.filter { !it.date.isBefore(from) && !it.date.isAfter(to) }
        return try {
            dao.replaceRange(
                from = from.toString(),
                to = to.toString(),
                days = days.map { it.toRows(fetchedAt, calendar.calendarVersion) },
                // The latest days around today stay; a far date the master opened stays with its week.
                keepFrom = minOf(today.minusDays(KEEP_PAST_DAYS), from.minusDays(KEEP_AROUND_DAYS)).toString(),
                keepTo = maxOf(today.plusDays(KEEP_FUTURE_DAYS), to.plusDays(KEEP_AROUND_DAYS)).toString(),
            )
            ApiResult.Success(Unit)
        } catch (e: CancellationException) {
            throw e
        } catch (e: RuntimeException) {
            // SQLite errors of the Room driver (disk full, corrupt file): report, keep the old cache.
            ApiResult.Failure(ApiError.Unexpected(e))
        }
    }

    internal companion object {
        const val KEEP_PAST_DAYS = 14L
        const val KEEP_FUTURE_DAYS = 62L
        const val KEEP_AROUND_DAYS = 7L
    }
}

private fun CalendarDay.toRows(fetchedAt: Long, calendarVersion: Long): CalendarDayRows {
    val date = date.toString()
    return CalendarDayRows(
        day = CalendarDayEntity(date, fetchedAt, calendarVersion),
        staff = staff.mapIndexed { index, it -> StaffDayEntity(date, it.staffId, index) },
        intervals = staff.flatMap { staffDay ->
            staffDay.workIntervals.map { it.toEntity(date, staffDay.staffId, IntervalKind.Work) } +
                staffDay.breaks.map { it.toEntity(date, staffDay.staffId, IntervalKind.Break) }
        },
        appointments = staff.flatMap { staffDay ->
            staffDay.appointments.map {
                CalendarAppointmentEntity(
                    id = it.id,
                    date = date,
                    staffId = staffDay.staffId,
                    status = it.status.apiValue.ifEmpty { UNKNOWN_STATUS },
                    startsAt = it.startsAt.toString(),
                    endsAt = it.endsAt.toString(),
                    bufferBeforeMin = it.bufferBeforeMin,
                    bufferAfterMin = it.bufferAfterMin,
                    clientName = it.clientName,
                    serviceNames = it.serviceNames,
                )
            }
        },
    )
}

private fun TimeSpan.toEntity(date: String, staffId: String, kind: IntervalKind) =
    IntervalEntity(date = date, staffId = staffId, kind = kind, startsAt = start.toString(), endsAt = end.toString())

/** A row that cannot be read (written by another build) is treated as not cached rather than crashing the screen. */
private fun CachedCalendarDay.toModelOrNull(): Cached<CalendarDay>? = runCatching {
    Cached(
        value = CalendarDay(
            date = LocalDate.parse(day.date),
            staff = staff.sortedBy { it.staffDay.position }.map { content ->
                StaffDay(
                    staffId = content.staffDay.staffId,
                    workIntervals = content.intervals.filter { it.kind == IntervalKind.Work }.toSpans(),
                    breaks = content.intervals.filter { it.kind == IntervalKind.Break }.toSpans(),
                    appointments = content.appointments.map { it.toModel() }.sortedBy { it.startsAt.toInstant() },
                )
            },
            calendarVersion = day.calendarVersion,
        ),
        fetchedAt = Instant.ofEpochMilli(day.fetchedAt),
    )
}.getOrNull()

private fun List<IntervalEntity>.toSpans() =
    map { TimeSpan(OffsetDateTime.parse(it.startsAt), OffsetDateTime.parse(it.endsAt)) }.sortedBy { it.start.toInstant() }

private fun CalendarAppointmentEntity.toModel() = CalendarAppointment(
    id = id,
    staffId = staffId,
    status = AppointmentStatus.fromApi(status),
    startsAt = OffsetDateTime.parse(startsAt),
    endsAt = OffsetDateTime.parse(endsAt),
    bufferBeforeMin = bufferBeforeMin,
    bufferAfterMin = bufferAfterMin,
    clientName = clientName,
    serviceNames = serviceNames,
)

/** Stored for a status this build does not know; read back as [AppointmentStatus.Unknown]. */
private const val UNKNOWN_STATUS = "unknown"
