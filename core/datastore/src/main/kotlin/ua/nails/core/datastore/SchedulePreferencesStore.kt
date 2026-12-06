package ua.nails.core.datastore

import androidx.datastore.core.DataStore
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/**
 * How the day screen shows a day on this device (plan 1.4.13): the stable key of `DayView` (`:core:model`); null —
 * never chosen. A device setting like the appearance: sign-out keeps it.
 */
@Serializable
data class StoredSchedulePreferences(
    @SerialName("day_view") val dayView: String? = null,
)

interface SchedulePreferencesStore {
    val preferences: Flow<StoredSchedulePreferences>

    suspend fun update(transform: (StoredSchedulePreferences) -> StoredSchedulePreferences)
}

@Singleton
internal class DataStoreSchedulePreferencesStore @Inject constructor(
    private val dataStore: DataStore<StoredSchedulePreferences>,
) : SchedulePreferencesStore {
    override val preferences: Flow<StoredSchedulePreferences> = dataStore.data.distinctUntilChanged()

    override suspend fun update(transform: (StoredSchedulePreferences) -> StoredSchedulePreferences) {
        dataStore.updateData(transform)
    }
}
