package ua.nails.core.data.calendar

import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.async
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.UnusedNetwork
import ua.nails.core.datastore.CalendarSlotsStore
import ua.nails.core.datastore.StoredSlotsState
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.FreeSlot
import ua.nails.core.model.NotOfferedReason
import ua.nails.core.model.OnlineBooking
import ua.nails.core.model.Session
import ua.nails.core.model.SlotService
import ua.nails.core.model.StaffSlotDay
import ua.nails.core.model.StaffSlots
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

/**
 * GET /calendar/slots kept for the widget's strip of the day (plan 1.4.13): only the reference services' answers,
 * date by date, of the sign-in that loaded them; the day screen still gets every answer from the server.
 */
class CachedCalendarSlotsRepositoryTest {
    private val kyiv = ZoneId.of("Europe/Kyiv")
    private val today = LocalDate.of(2026, 12, 7)
    private val clock = Clock.fixed(Instant.parse("2026-12-07T08:00:00Z"), kyiv)
    private val store = InMemorySlotsStore()
    private val sessions = Sessions(session("k1"))
    private val network = SlotsNetwork()
    private val repository = CachedCalendarSlotsRepository(network, store, sessions, clock)

    @Test
    fun referenceAnswersAreKeptDateByDate() = runTest {
        network.answer = CompletableDeferred(ApiResult.Success(answer(today, today.plusDays(1), version = 5)))
        repository.slots(today, today.plusDays(1))

        val cached = repository.observeCached(today, today.plusDays(6)).first()
        assertEquals(setOf(today, today.plusDays(1)), cached.keys)
        val first = cached.getValue(today)
        assertEquals(today, first.from)
        assertEquals(today, first.to)
        assertEquals(5L, first.calendarVersion)
        assertEquals(answer(today, today.plusDays(1), version = 5).only(today), first)
        assertEquals(listOf(today.plusDays(1)), cached.getValue(today.plusDays(1)).staff.single().days.map { it.date })
    }

    @Test
    fun aLaterAnswerReplacesItsDatesOnly() = runTest {
        network.answer = CompletableDeferred(ApiResult.Success(answer(today, today.plusDays(2), version = 5)))
        repository.slots(today, today.plusDays(2))
        // The day screen asks one shown day.
        network.answer = CompletableDeferred(ApiResult.Success(answer(today.plusDays(1), today.plusDays(1), version = 6)))
        repository.slots(today.plusDays(1), today.plusDays(1))

        val cached = repository.observeCached(today, today.plusDays(6)).first()
        assertEquals(listOf(5L, 6L, 5L), (0L..2L).map { cached.getValue(today.plusDays(it)).calendarVersion })
    }

    @Test
    fun anotherServiceOrAFailureKeepsWhatWasThere() = runTest {
        network.answer = CompletableDeferred(ApiResult.Success(answer(today, today, version = 5)))
        repository.slots(today, today)

        network.answer = CompletableDeferred(ApiResult.Success(answer(today, today, version = 9)))
        repository.slots(today, today, serviceId = "other")
        network.answer = CompletableDeferred(ApiResult.Failure(ApiError.Network(java.io.IOException("offline"))))
        repository.slots(today, today)

        assertEquals(5L, repository.observeCached(today, today).first().getValue(today).calendarVersion)
        assertEquals("every answer still goes to the screen", 3, network.calls)
    }

    @Test
    fun aMasterWithoutTheDateStaysWithoutIt() = runTest {
        val bare = answer(today, today, version = 1).let { it.copy(staff = it.staff + StaffSlots("s2", OnlineBooking.StaffDisabled, null, emptyList())) }
        network.answer = CompletableDeferred(ApiResult.Success(bare))
        repository.slots(today, today)

        val cached = repository.observeCached(today, today).first().getValue(today)
        assertEquals(null, cached.day("s2", today))
        assertEquals(OnlineBooking.StaffDisabled, cached.staff("s2")?.onlineBooking)
    }

    @Test
    fun onlyDatesAroundTodayAreKept() = runTest {
        network.answer = CompletableDeferred(ApiResult.Success(answer(today.minusDays(3), today.minusDays(2), version = 1)))
        repository.slots(today.minusDays(3), today.minusDays(2))
        network.answer = CompletableDeferred(ApiResult.Success(answer(today, today, version = 2)))
        repository.slots(today, today)

        assertEquals(listOf(today.toString()), store.state.first().days.map { it.date })
    }

    @Test
    fun anotherSignInNeverSeesThemAndALateAnswerIsNotKept() = runTest {
        network.answer = CompletableDeferred(ApiResult.Success(answer(today, today, version = 5)))
        repository.slots(today, today)
        sessions.state.value = session("k2")
        assertTrue(repository.observeCached(today, today).first().isEmpty())
        sessions.state.value = null
        assertTrue(repository.observeCached(today, today).first().isEmpty())

        sessions.state.value = session("k3")
        network.answer = CompletableDeferred()
        val call = async { repository.slots(today, today) }
        testScheduler.runCurrent()
        sessions.state.value = session("k4")
        network.answer.complete(ApiResult.Success(answer(today, today, version = 7)))
        call.await()
        assertEquals("k1", store.state.first().owner)
    }

    private fun answer(from: LocalDate, to: LocalDate, version: Long): CalendarSlots {
        val dates = generateSequence(from) { it.plusDays(1) }.takeWhile { !it.isAfter(to) }.toList()
        return CalendarSlots(
            from = from,
            to = to,
            timeZone = kyiv,
            calendarVersion = version,
            asOf = OffsetDateTime.parse("2026-12-07T10:00:00+02:00"),
            serviceId = null,
            addonIds = emptyList(),
            staff = listOf(
                StaffSlots(
                    staffId = "s1",
                    onlineBooking = OnlineBooking.Enabled,
                    service = SlotService("svc", "Експрес-манікюр", 45),
                    days = dates.map { date ->
                        val start = date.atTime(11, 30).atZone(kyiv).toOffsetDateTime()
                        StaffSlotDay(
                            date = date,
                            stepMin = 45,
                            slots = listOf(
                                FreeSlot(start, start.plusMinutes(45), offered = true, notOfferedReason = null),
                                FreeSlot(start.plusHours(4), start.plusHours(4).plusMinutes(45), offered = false, notOfferedReason = NotOfferedReason.Compaction),
                            ),
                        )
                    },
                ),
            ),
        )
    }

    private fun CalendarSlots.only(date: LocalDate) =
        copy(from = date, to = date, staff = staff.map { it.copy(days = it.days.filter { day -> day.date == date }) })

    private fun session(key: String) = Session(userName = "Олена", tenantName = "Демо", timeZone = kyiv, key = key)

    private class SlotsNetwork : UnusedNetwork() {
        var answer = CompletableDeferred<ApiResult<CalendarSlots>>()
        var calls = 0

        override suspend fun calendarSlots(from: LocalDate, to: LocalDate, serviceId: String?, addonIds: List<String>): ApiResult<CalendarSlots> {
            calls++
            return answer.await()
        }
    }

    private class Sessions(initial: Session?) : SessionRepository {
        val state = MutableStateFlow(initial)
        override val session: Flow<Session?> = state

        override suspend fun login(phone: String, code: String): ApiResult<Session> = error("not used")

        override suspend fun refreshProfile(): ApiResult<Unit> = error("not used")

        override suspend fun logout() = error("not used")
    }
}

/** [CalendarSlotsStore] in memory. */
internal class InMemorySlotsStore : CalendarSlotsStore {
    private val flow = MutableStateFlow(StoredSlotsState())
    override val state: Flow<StoredSlotsState> = flow

    override suspend fun update(transform: (StoredSlotsState) -> StoredSlotsState) {
        flow.value = transform(flow.value)
    }

    override suspend fun clear() {
        flow.value = StoredSlotsState()
    }
}
