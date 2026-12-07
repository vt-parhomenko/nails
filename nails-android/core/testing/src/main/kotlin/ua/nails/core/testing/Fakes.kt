package ua.nails.core.testing

import java.time.Instant
import java.time.LocalDate
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.map
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.calendar.CalendarRepository
import ua.nails.core.data.connectivity.ConnectivityMonitor
import ua.nails.core.data.connectivity.ConnectivityStatus
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.data.refresh.RefreshSignal
import ua.nails.core.model.Cached
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.Session
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

/** Session in memory; [session] is a hot state that tests change directly. */
class FakeSessionRepository(initial: Session? = null) : SessionRepository {
    val state = MutableStateFlow(initial)
    val loginCalls = mutableListOf<Pair<String, String>>()
    var nextLogin = CompletableDeferred<ApiResult<Session>>(ApiResult.Failure(ApiError.Unexpected(IllegalStateException("not set"))))
    var refreshProfileCalls = 0
    var logouts = 0

    override val session: Flow<Session?> = state

    override suspend fun login(phone: String, code: String): ApiResult<Session> {
        loginCalls += phone to code
        return nextLogin.await()
    }

    override suspend fun refreshProfile(): ApiResult<Unit> {
        refreshProfileCalls++
        return ApiResult.Success(Unit)
    }

    override suspend fun logout() {
        logouts++
        state.value = null
    }
}

/**
 * Cache + server in memory. [server] is what GET /calendar would return now; [refresh] copies the requested days
 * from it into [cache] (days missing on the server disappear), unless [failure] is set or a [pending] answer is
 * awaited.
 */
class FakeCalendarRepository(private val now: () -> Instant = { Instant.parse("2026-12-07T08:00:00Z") }) : CalendarRepository {
    val cache = MutableStateFlow<Map<LocalDate, Cached<CalendarDay>>>(emptyMap())
    var server: Map<LocalDate, CalendarDay> = emptyMap()
    var failure: ApiError? = null
    var pending: CompletableDeferred<Unit>? = null
    val refreshCalls = mutableListOf<ClosedRange<LocalDate>>()

    override fun observeCached(from: LocalDate, to: LocalDate): Flow<Map<LocalDate, Cached<CalendarDay>>> =
        cache.map { days -> days.filterKeys { !it.isBefore(from) && !it.isAfter(to) } }

    override fun observeCachedAppointment(id: String): Flow<CalendarAppointment?> =
        cache.map { days -> days.values.flatMap { it.value.appointments }.firstOrNull { it.id == id } }

    override suspend fun refresh(from: LocalDate, to: LocalDate): ApiResult<Unit> {
        refreshCalls += from..to
        pending?.let {
            pending = null
            it.await()
        }
        failure?.let { return ApiResult.Failure(it) }
        val range = generateSequence(from) { it.plusDays(1) }.takeWhile { !it.isAfter(to) }.toSet()
        val fetchedAt = now()
        cache.value = cache.value.filterKeys { it !in range } +
            server.filterKeys { it in range }.mapValues { (_, day) -> Cached(day, fetchedAt) }
        return ApiResult.Success(Unit)
    }

    /** Puts [days] into the cache as if loaded at [at]. */
    fun seed(vararg days: CalendarDay, at: Instant = now()) {
        cache.value = cache.value + days.associate { it.date to Cached(it, at) }
    }
}

/** Signals are emitted by tests with [emit]. */
class FakeRefreshCoordinator : RefreshCoordinator {
    private val _signals = MutableSharedFlow<RefreshSignal>(extraBufferCapacity = 8)
    override val signals: Flow<RefreshSignal> = _signals

    fun emit(signal: RefreshSignal) {
        check(_signals.tryEmit(signal)) { "signal buffer is full" }
    }

    override fun onRealtimeEvent(type: String, data: String?) = Unit

    override fun onRealtimeResumed() = Unit

    override fun onPushRefresh() = Unit
}

class FakeConnectivityMonitor(initial: ConnectivityStatus = ConnectivityStatus.Online) : ConnectivityMonitor {
    val state = MutableStateFlow(initial)
    override val status: StateFlow<ConnectivityStatus> = state
}
