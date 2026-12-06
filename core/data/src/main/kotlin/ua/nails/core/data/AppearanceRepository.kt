package ua.nails.core.data

import javax.inject.Inject
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.map
import ua.nails.core.datastore.AppearanceStore
import ua.nails.core.model.Appearance
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.model.ThemeMode

/**
 * Color scheme and light/dark mode of the app on this device (plan 1.4.12). `MainActivity` applies [appearance] to
 * the theme as it changes, so a choice in the settings shows at once on every screen; the home screen widget
 * (plan 1.4.11) reads the same flow. Device setting, not account data: [AccountDataCleaner] keeps it.
 */
interface AppearanceRepository {
    /** A new user (nothing stored) gets violet and the system's light/dark mode. */
    val appearance: Flow<Appearance>

    suspend fun setColorScheme(name: ColorSchemeName)

    suspend fun setThemeMode(mode: ThemeMode)
}

internal class DeviceAppearanceRepository @Inject constructor(
    private val store: AppearanceStore,
) : AppearanceRepository {
    override val appearance: Flow<Appearance> = store.appearance
        .map { Appearance(ColorSchemeName.fromKey(it.colorScheme), ThemeMode.fromKey(it.themeMode)) }
        .distinctUntilChanged()

    override suspend fun setColorScheme(name: ColorSchemeName) = store.update { it.copy(colorScheme = name.key) }

    override suspend fun setThemeMode(mode: ThemeMode) = store.update { it.copy(themeMode = mode.key) }
}
