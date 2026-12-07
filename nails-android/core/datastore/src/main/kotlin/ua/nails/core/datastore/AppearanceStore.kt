package ua.nails.core.datastore

import androidx.datastore.core.DataStore
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

/**
 * The color scheme and light/dark mode chosen on this device (plan 1.4.12). Values are the stable keys of
 * `ColorSchemeName` and `ThemeMode` (`:core:model`); null — never chosen. Not part of the account: sign-out keeps it.
 */
@Serializable
data class StoredAppearance(
    @SerialName("color_scheme") val colorScheme: String? = null,
    @SerialName("theme_mode") val themeMode: String? = null,
)

interface AppearanceStore {
    val appearance: Flow<StoredAppearance>

    suspend fun update(transform: (StoredAppearance) -> StoredAppearance)
}

@Singleton
internal class DataStoreAppearanceStore @Inject constructor(
    private val dataStore: DataStore<StoredAppearance>,
) : AppearanceStore {
    override val appearance: Flow<StoredAppearance> = dataStore.data.distinctUntilChanged()

    override suspend fun update(transform: (StoredAppearance) -> StoredAppearance) {
        dataStore.updateData(transform)
    }
}
