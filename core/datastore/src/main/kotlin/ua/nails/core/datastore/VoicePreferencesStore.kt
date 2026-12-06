package ua.nails.core.datastore

import androidx.datastore.core.DataStore
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/**
 * Voice settings chosen on this device (plan 1.4.5): stable keys of `SpeechRecognition` and `MicPressMode`
 * (`:core:model`); null — never chosen. A device setting like the appearance: sign-out keeps it.
 */
@Serializable
data class StoredVoicePreferences(
    val recognition: String? = null,
    @SerialName("press_mode") val pressMode: String? = null,
)

interface VoicePreferencesStore {
    val preferences: Flow<StoredVoicePreferences>

    suspend fun update(transform: (StoredVoicePreferences) -> StoredVoicePreferences)
}

@Singleton
internal class DataStoreVoicePreferencesStore @Inject constructor(
    private val dataStore: DataStore<StoredVoicePreferences>,
) : VoicePreferencesStore {
    override val preferences: Flow<StoredVoicePreferences> = dataStore.data.distinctUntilChanged()

    override suspend fun update(transform: (StoredVoicePreferences) -> StoredVoicePreferences) {
        dataStore.updateData(transform)
    }
}
