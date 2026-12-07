package ua.nails.core.datastore

import androidx.datastore.core.DataStoreFactory
import androidx.datastore.core.handlers.ReplaceFileCorruptionHandler
import java.io.File
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.Job
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.UnconfinedTestDispatcher
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder

/** The widget's kept GET /calendar/slots (plan 1.4.13): survives a restart, is cleared, a broken file is dropped. */
@OptIn(ExperimentalCoroutinesApi::class)
class CalendarSlotsStoreTest {
    @get:Rule
    val tmp = TemporaryFolder()

    private lateinit var file: File

    private val day = StoredSlotsDay(
        date = "2026-12-10",
        timeZone = "Europe/Kyiv",
        calendarVersion = 42,
        asOf = "2026-12-07T01:14:00+02:00",
        staff = listOf(
            StoredStaffSlotDay(
                staffId = "s1",
                onlineBooking = "enabled",
                serviceId = "svc",
                serviceName = "Експрес-манікюр",
                serviceDurationMin = 45,
                stepMin = 45,
                slots = listOf(
                    StoredFreeSlot("2026-12-10T11:30:00+02:00", "2026-12-10T12:15:00+02:00", offered = true),
                    StoredFreeSlot("2026-12-10T15:30:00+02:00", "2026-12-10T16:15:00+02:00", offered = false, reason = "compaction"),
                ),
            ),
            StoredStaffSlotDay(staffId = "s2", onlineBooking = "staff_disabled", hasDay = false),
        ),
    )

    @Before
    fun setUp() {
        file = File(tmp.root, "calendar_slots.json")
    }

    private fun CoroutineScope.store(): CalendarSlotsStore = DataStoreCalendarSlotsStore(
        DataStoreFactory.create(
            serializer = JsonSerializer(StoredSlotsState.serializer(), StoredSlotsState()),
            corruptionHandler = ReplaceFileCorruptionHandler { StoredSlotsState() },
            scope = this,
            produceFile = { file },
        ),
    )

    @Test
    fun answersSurviveARestartAndGoOnClear() = runTest(UnconfinedTestDispatcher()) {
        val first = CoroutineScope(coroutineContext + Job())
        first.store().update { StoredSlotsState(owner = "k1", days = listOf(day)) }
        first.cancel()

        val second = CoroutineScope(coroutineContext + Job())
        val store = second.store()
        assertEquals(StoredSlotsState(owner = "k1", days = listOf(day)), store.state.first())
        assertFalse("no client names or phones in the file", file.readText().contains("client"))

        store.clear()
        assertEquals(StoredSlotsState(), store.state.first())
        second.cancel()
    }

    @Test
    fun brokenFileIsDropped() = runTest(UnconfinedTestDispatcher()) {
        file.writeText("{not json")
        val scope = CoroutineScope(coroutineContext + Job())
        assertEquals(StoredSlotsState(), scope.store().state.first())
        scope.cancel()
    }
}
