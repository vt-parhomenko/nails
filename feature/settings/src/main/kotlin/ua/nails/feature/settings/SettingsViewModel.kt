package ua.nails.feature.settings

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import javax.inject.Inject
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import ua.nails.core.data.AppearanceRepository
import ua.nails.core.model.Appearance
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.model.ThemeMode

/** [appearance] is null until the stored choice is read. */
data class SettingsUiState(val appearance: Appearance? = null)

/**
 * «Налаштування»: color scheme and light/dark mode (plan 1.4.12). A device setting: works offline and applies at
 * once — `MainActivity` follows the same [AppearanceRepository]. Plan 1.4.5 adds profile, notifications and voice.
 */
@HiltViewModel
class SettingsViewModel @Inject constructor(
    private val appearances: AppearanceRepository,
) : ViewModel() {

    val state: StateFlow<SettingsUiState> = appearances.appearance
        .map { SettingsUiState(it) }
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(STOP_TIMEOUT_MS), SettingsUiState())

    fun selectColorScheme(name: ColorSchemeName) {
        viewModelScope.launch { appearances.setColorScheme(name) }
    }

    fun selectThemeMode(mode: ThemeMode) {
        viewModelScope.launch { appearances.setThemeMode(mode) }
    }

    private companion object {
        const val STOP_TIMEOUT_MS = 5_000L
    }
}
