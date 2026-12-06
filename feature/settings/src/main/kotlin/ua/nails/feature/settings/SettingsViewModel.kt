package ua.nails.feature.settings

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import javax.inject.Inject
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import ua.nails.core.data.AppearanceRepository
import ua.nails.core.data.StatsRepository
import ua.nails.core.data.VoicePreferencesRepository
import ua.nails.core.model.Appearance
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.model.CreditUsage
import ua.nails.core.model.MicPressMode
import ua.nails.core.model.SpeechRecognition
import ua.nails.core.model.ThemeMode
import ua.nails.core.model.VoicePreferences
import ua.nails.core.network.ApiResult

/** [appearance] is null until the stored choice is read; [usage] — null until loaded (or when it cannot be). */
data class SettingsUiState(
    val appearance: Appearance? = null,
    val voice: VoicePreferences = VoicePreferences(),
    val usage: CreditUsage? = null,
)

/**
 * «Налаштування» (architecture 10.4): the profile, color scheme and light/dark mode (plan 1.4.12), notifications,
 * voice (a stub until milestone 1.6: the choice is kept on the device) and the credits left for AI and SMS in percent
 * (plan 1.4.5, `GET /usage`). Device settings work offline and apply at once.
 */
@HiltViewModel
class SettingsViewModel @Inject constructor(
    private val appearances: AppearanceRepository,
    private val voices: VoicePreferencesRepository,
    private val stats: StatsRepository,
) : ViewModel() {

    private val usage = MutableStateFlow<CreditUsage?>(null)

    val state: StateFlow<SettingsUiState> = combine(
        appearances.appearance,
        voices.preferences,
        usage,
    ) { appearance, voice, usage -> SettingsUiState(appearance, voice, usage) }
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(STOP_TIMEOUT_MS), SettingsUiState())

    /** The screen is shown: the credits are re-read (they change with every voice command and SMS). */
    fun onVisible() {
        viewModelScope.launch {
            // A failure (offline, an older server without GET /usage) keeps what was shown, or no row at all.
            (stats.usage() as? ApiResult.Success)?.let { usage.value = it.value }
        }
    }

    fun selectColorScheme(name: ColorSchemeName) {
        viewModelScope.launch { appearances.setColorScheme(name) }
    }

    fun selectThemeMode(mode: ThemeMode) {
        viewModelScope.launch { appearances.setThemeMode(mode) }
    }

    fun selectRecognition(recognition: SpeechRecognition) {
        viewModelScope.launch { voices.setRecognition(recognition) }
    }

    fun selectPressMode(mode: MicPressMode) {
        viewModelScope.launch { voices.setPressMode(mode) }
    }

    private companion object {
        const val STOP_TIMEOUT_MS = 5_000L
    }
}
