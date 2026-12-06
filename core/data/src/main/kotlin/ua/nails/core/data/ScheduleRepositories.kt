package ua.nails.core.data

import java.time.Clock
import java.time.LocalDate
import javax.inject.Inject
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.firstOrNull
import kotlinx.coroutines.launch
import ua.nails.core.data.calendar.CalendarRepository
import ua.nails.core.model.BookingRules
import ua.nails.core.model.BookingRulesPeriod
import ua.nails.core.model.RuleOverrides
import ua.nails.core.model.ScheduleException
import ua.nails.core.model.ScheduleExceptionDraft
import ua.nails.core.model.ScheduleInterval
import ua.nails.core.model.Session
import ua.nails.core.model.WeeklyTemplate
import ua.nails.core.network.ApiResult
import ua.nails.core.network.MasterNetworkDataSource

/**
 * A master's schedule online (architecture 7.17): the weekly template and exceptions. The owner changes anyone's,
 * a studio master — their own. The server recounts free windows itself (`calendar_version`, 6.8); the only local
 * copy is the calendar cache of «Сьогодні» and «Тиждень», which this repository re-reads in the background after
 * every change for the cached days it touched, so the day view shows the new working time.
 */
interface ScheduleRepository {
    suspend fun templates(staffId: String): ApiResult<List<WeeklyTemplate>>

    /** The template whole from [validFrom] (null — today); answers with the versions as after the change. */
    suspend fun setTemplate(staffId: String, validFrom: LocalDate?, intervals: List<ScheduleInterval>): ApiResult<List<WeeklyTemplate>>

    /** Exceptions touching [from]..[to] (at most [MasterNetworkDataSource.MAX_SCHEDULE_DAYS] days). */
    suspend fun exceptions(staffId: String, from: LocalDate, to: LocalDate): ApiResult<List<ScheduleException>>

    suspend fun createException(staffId: String, exception: ScheduleExceptionDraft): ApiResult<ScheduleException>

    /** [previous] — the exception as it was, so the cache of its old dates is re-read too. */
    suspend fun updateException(staffId: String, previous: ScheduleException, exception: ScheduleExceptionDraft): ApiResult<ScheduleException>

    suspend fun deleteException(staffId: String, exception: ScheduleException): ApiResult<Unit>
}

/**
 * Booking rules online (architecture 7.18): general ones and periods. Shared by the studio; only the owner changes
 * them (403 for a studio master). They do not touch the calendar cache: it holds working time, not rules.
 */
interface BookingRulesRepository {
    suspend fun rules(): ApiResult<BookingRules>

    suspend fun update(rules: BookingRules): ApiResult<BookingRules>

    suspend fun periods(): ApiResult<List<BookingRulesPeriod>>

    suspend fun createPeriod(dateFrom: LocalDate, dateTo: LocalDate?, rules: RuleOverrides): ApiResult<BookingRulesPeriod>

    suspend fun updatePeriod(id: String, version: Long, dateFrom: LocalDate, dateTo: LocalDate?, rules: RuleOverrides): ApiResult<BookingRulesPeriod>

    suspend fun deletePeriod(id: String): ApiResult<Unit>
}

internal class OnlineScheduleRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
    private val calendar: CalendarRepository,
    private val sessions: SessionRepository,
    private val clock: Clock,
    @ApplicationScope private val scope: CoroutineScope,
) : ScheduleRepository {

    override suspend fun templates(staffId: String): ApiResult<List<WeeklyTemplate>> = network.scheduleTemplates(staffId)

    override suspend fun setTemplate(
        staffId: String,
        validFrom: LocalDate?,
        intervals: List<ScheduleInterval>,
    ): ApiResult<List<WeeklyTemplate>> =
        network.setScheduleTemplate(staffId, validFrom, intervals).also { if (it is ApiResult.Success) refreshCached(validFrom, null) }

    override suspend fun exceptions(staffId: String, from: LocalDate, to: LocalDate): ApiResult<List<ScheduleException>> =
        network.scheduleExceptions(staffId, from, to)

    override suspend fun createException(staffId: String, exception: ScheduleExceptionDraft): ApiResult<ScheduleException> =
        network.createScheduleException(staffId, exception)
            .also { if (it is ApiResult.Success) refreshCached(exception.dateFrom, exception.dateTo) }

    override suspend fun updateException(
        staffId: String,
        previous: ScheduleException,
        exception: ScheduleExceptionDraft,
    ): ApiResult<ScheduleException> =
        network.updateScheduleException(staffId, previous.id, previous.version, exception).also {
            if (it is ApiResult.Success) {
                refreshCached(minOf(previous.dateFrom, exception.dateFrom), maxOf(previous.dateTo, exception.dateTo))
            }
        }

    override suspend fun deleteException(staffId: String, exception: ScheduleException): ApiResult<Unit> =
        network.deleteScheduleException(staffId, exception.id)
            .also { if (it is ApiResult.Success) refreshCached(exception.dateFrom, exception.dateTo) }

    /**
     * Re-reads the cached days of [from]..[to] (null — from today / without an end) in the background: only the
     * window the cache keeps (today … +[CACHE_AHEAD_DAYS]), in requests the calendar allows.
     */
    private fun refreshCached(from: LocalDate?, to: LocalDate?) {
        scope.launch {
            val zone = sessions.session.firstOrNull()?.timeZone ?: Session.DEFAULT_TIME_ZONE
            val today = LocalDate.now(clock.withZone(zone))
            var start = maxOf(from ?: today, today)
            val end = minOf(to ?: today.plusDays(CACHE_AHEAD_DAYS), today.plusDays(CACHE_AHEAD_DAYS))
            while (!start.isAfter(end)) {
                val chunkEnd = minOf(end, start.plusDays(MasterNetworkDataSource.MAX_CALENDAR_DAYS - 1L))
                if (calendar.refresh(start, chunkEnd) is ApiResult.Failure) return@launch
                start = chunkEnd.plusDays(1)
            }
        }
    }

    private companion object {
        /** How far ahead the calendar cache keeps days (`OfflineFirstCalendarRepository`). */
        const val CACHE_AHEAD_DAYS = 62L
    }
}

internal class OnlineBookingRulesRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
) : BookingRulesRepository {
    override suspend fun rules(): ApiResult<BookingRules> = network.bookingRules()

    override suspend fun update(rules: BookingRules): ApiResult<BookingRules> = network.setBookingRules(rules)

    override suspend fun periods(): ApiResult<List<BookingRulesPeriod>> = network.bookingRulesPeriods()

    override suspend fun createPeriod(dateFrom: LocalDate, dateTo: LocalDate?, rules: RuleOverrides): ApiResult<BookingRulesPeriod> =
        network.createBookingRulesPeriod(dateFrom, dateTo, rules)

    override suspend fun updatePeriod(
        id: String,
        version: Long,
        dateFrom: LocalDate,
        dateTo: LocalDate?,
        rules: RuleOverrides,
    ): ApiResult<BookingRulesPeriod> = network.updateBookingRulesPeriod(id, version, dateFrom, dateTo, rules)

    override suspend fun deletePeriod(id: String): ApiResult<Unit> = network.deleteBookingRulesPeriod(id)
}
