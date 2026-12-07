package ua.nails.core.datastore

import androidx.datastore.core.DataStore
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/**
 * The last answers of GET /calendar/slots for the reference services, date by date (plan 1.4.13, architecture 10.23):
 * the home screen widget draws the strip of the day from them, with the states of the day screen, while the app is
 * closed. Only free times and whether clients may book them, no names: plain JSON. [owner] is the `Session.key` of
 * the sign-in that loaded the answers; cleared with the account's data. Fields as the server sends them (moments in
 * ISO 8601 with the tenant offset, dates `YYYY-MM-DD`); new fields must have defaults.
 */
@Serializable
data class StoredSlotsState(
    val owner: String? = null,
    val days: List<StoredSlotsDay> = emptyList(),
)

/** One date of an answer: the slots of every master with what the answer said about the whole request. */
@Serializable
data class StoredSlotsDay(
    val date: String,
    @SerialName("time_zone") val timeZone: String,
    @SerialName("calendar_version") val calendarVersion: Long,
    @SerialName("as_of") val asOf: String,
    val staff: List<StoredStaffSlotDay> = emptyList(),
)

@Serializable
data class StoredStaffSlotDay(
    @SerialName("staff_id") val staffId: String,
    /** API value of `online_booking`. */
    @SerialName("online_booking") val onlineBooking: String,
    @SerialName("service_id") val serviceId: String? = null,
    @SerialName("service_name") val serviceName: String? = null,
    @SerialName("service_duration_min") val serviceDurationMin: Int? = null,
    /** The answer had this date for the master (false — nothing to say, as for a master without a service). */
    @SerialName("has_day") val hasDay: Boolean = true,
    @SerialName("step_min") val stepMin: Int? = null,
    val slots: List<StoredFreeSlot> = emptyList(),
)

@Serializable
data class StoredFreeSlot(
    val start: String,
    val end: String,
    val offered: Boolean,
    /** API value of `not_offered_reason`. */
    val reason: String? = null,
)

interface CalendarSlotsStore {
    val state: Flow<StoredSlotsState>

    /** Replaces the state at once (read, merge and write in one step, so concurrent answers do not lose dates). */
    suspend fun update(transform: (StoredSlotsState) -> StoredSlotsState)

    suspend fun clear()
}

@Singleton
internal class DataStoreCalendarSlotsStore @Inject constructor(
    private val dataStore: DataStore<StoredSlotsState>,
) : CalendarSlotsStore {
    override val state: Flow<StoredSlotsState> = dataStore.data.distinctUntilChanged()

    override suspend fun update(transform: (StoredSlotsState) -> StoredSlotsState) {
        dataStore.updateData(transform)
    }

    override suspend fun clear() {
        dataStore.updateData { StoredSlotsState() }
    }
}
