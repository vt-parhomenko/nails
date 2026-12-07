package ua.nails.core.testing

import java.time.LocalDate
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.map
import ua.nails.core.data.SchedulePreferencesRepository
import ua.nails.core.data.calendar.CalendarSlotsRepository
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.DayView
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

/**
 * GET /calendar/slots in memory: [server] answers for a date (what the server would say now), [failure] fails every
 * call, [pending] holds the next answer until completed. Every call is in [calls] as (from, service). [cached] — the
 * answers kept for the widget, one per date; a successful call without a service keeps its dates there.
 */
class FakeCalendarSlotsRepository : CalendarSlotsRepository {
    var server: Map<LocalDate, CalendarSlots> = emptyMap()
    var failure: ApiError? = null
    var pending: CompletableDeferred<Unit>? = null
    val calls = mutableListOf<Pair<LocalDate, String?>>()
    val cached = MutableStateFlow<Map<LocalDate, CalendarSlots>>(emptyMap())

    override fun observeCached(from: LocalDate, to: LocalDate): Flow<Map<LocalDate, CalendarSlots>> =
        cached.map { days -> days.filterKeys { it in from..to } }

    override suspend fun slots(from: LocalDate, to: LocalDate, serviceId: String?, addonIds: List<String>): ApiResult<CalendarSlots> {
        calls += from to serviceId
        pending?.let {
            pending = null
            it.await()
        }
        failure?.let { return ApiResult.Failure(it) }
        val answer = server[from] ?: return ApiResult.Failure(ApiError.Unexpected(IllegalStateException("no slots for $from")))
        if (serviceId == null && addonIds.isEmpty()) {
            // As the real repository keeps them: date by date.
            val dates = generateSequence(answer.from) { it.plusDays(1) }.takeWhile { !it.isAfter(answer.to) }
            cached.value += dates.associateWith { date ->
                answer.copy(from = date, to = date, staff = answer.staff.map { it.copy(days = it.days.filter { day -> day.date == date }) })
            }
        }
        return ApiResult.Success(answer)
    }
}

/** The device's day view setting in memory; [state] is what is "stored". */
class FakeSchedulePreferencesRepository(initial: DayView = DayView.Default) : SchedulePreferencesRepository {
    val state = MutableStateFlow(initial)

    override val dayView: Flow<DayView> = state

    override suspend fun setDayView(view: DayView) {
        state.value = view
    }
}
