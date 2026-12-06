package ua.nails.feature.settings

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import javax.inject.Inject
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch
import ua.nails.core.data.AppearanceRepository
import ua.nails.core.data.ProfileRepository
import ua.nails.core.data.StatsRepository
import ua.nails.core.data.VoicePreferencesRepository
import ua.nails.core.model.Appearance
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.model.CreditUsage
import ua.nails.core.model.MicPressMode
import ua.nails.core.model.SpeechRecognition
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantProfile
import ua.nails.core.model.TenantProfileChanges
import ua.nails.core.model.ThemeMode
import ua.nails.core.model.VoicePreferences
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.toUserError

/**
 * [appearance] is null until the stored choice is read; [usage] — null until loaded (or when it cannot be);
 * [isModeSaving] — «Режим роботи» is being changed on the server.
 */
data class SettingsUiState(
    val appearance: Appearance? = null,
    val voice: VoicePreferences = VoicePreferences(),
    val usage: CreditUsage? = null,
    val isModeSaving: Boolean = false,
)

sealed interface SettingsEffect {
    /** The server took the new mode; the session profile (`GET /me`) is re-read, so the interface follows it. */
    data class ModeChanged(val mode: TenantMode) : SettingsEffect

    data class ShowError(val error: UserError) : SettingsEffect

    /** A text of the server, e.g. why solo can't be chosen while several masters are active. */
    data class ShowText(val text: String) : SettingsEffect
}

/**
 * «Налаштування» (architecture 10.4): the profile, color scheme and light/dark mode (plan 1.4.12), notifications,
 * voice (a stub until milestone 1.6: the choice is kept on the device), the credits left for AI and SMS in percent
 * (plan 1.4.5, `GET /usage`) and, for the owner, «Режим роботи» solo / studio (ТЗ «соло майстер / салон», `PATCH /tenant`
 * with `mode`). Device settings work offline and apply at once.
 */
@HiltViewModel
class SettingsViewModel @Inject constructor(
    private val appearances: AppearanceRepository,
    private val voices: VoicePreferencesRepository,
    private val stats: StatsRepository,
    private val profiles: ProfileRepository,
) : ViewModel() {

    private val usage = MutableStateFlow<CreditUsage?>(null)
    private val modeSaving = MutableStateFlow(false)

    private val _effects = Channel<SettingsEffect>(Channel.BUFFERED)
    val effects: Flow<SettingsEffect> = _effects.receiveAsFlow()

    val state: StateFlow<SettingsUiState> = combine(
        appearances.appearance,
        voices.preferences,
        usage,
        modeSaving,
    ) { appearance, voice, usage, modeSaving -> SettingsUiState(appearance, voice, usage, modeSaving) }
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

    /**
     * Owner only: `PATCH /tenant {mode}` with the current version (a fresh `GET /tenant`, so a profile edited meanwhile
     * on another phone is not a 412 the master has to understand; one more try on 412). The repository then re-reads
     * `GET /me`, and the interface follows the new mode (studio controls, «Майстри»). Solo while several masters are
     * active — the server's text (422 `errors.mode`).
     */
    fun selectMode(target: TenantMode) {
        if (modeSaving.value) return
        modeSaving.value = true
        viewModelScope.launch {
            val result = changeMode(target, retryOnStale = true)
            modeSaving.value = false
            when (result) {
                is ApiResult.Success -> _effects.send(SettingsEffect.ModeChanged(result.value.mode))
                is ApiResult.Failure -> {
                    val serverText = result.error.problem?.fieldErrors?.get("mode")?.firstOrNull()
                    _effects.send(
                        if (result.error.problemCode == ProblemCode.VALIDATION_FAILED && serverText != null) {
                            SettingsEffect.ShowText(serverText)
                        } else {
                            SettingsEffect.ShowError(result.error.toUserError())
                        },
                    )
                }
            }
        }
    }

    private suspend fun changeMode(target: TenantMode, retryOnStale: Boolean): ApiResult<TenantProfile> {
        val profile = when (val loaded = profiles.profile()) {
            is ApiResult.Success -> loaded.value
            is ApiResult.Failure -> return loaded
        }
        // Sent even when the server already has it: the session profile is re-read either way.
        val result = profiles.update(profile.version, TenantProfileChanges(mode = target))
        if (retryOnStale && result is ApiResult.Failure && result.error.problemCode == ProblemCode.VERSION_MISMATCH) {
            return changeMode(target, retryOnStale = false)
        }
        return result
    }

    private companion object {
        const val STOP_TIMEOUT_MS = 5_000L
    }
}
