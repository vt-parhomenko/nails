package ua.nails.core.testing

import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import ua.nails.core.data.AppearanceRepository
import ua.nails.core.model.Appearance
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.model.ThemeMode

/** The device's appearance setting in memory; [state] is what is "stored". */
class FakeAppearanceRepository(initial: Appearance = Appearance()) : AppearanceRepository {
    val state = MutableStateFlow(initial)

    override val appearance: Flow<Appearance> = state

    override suspend fun setColorScheme(name: ColorSchemeName) {
        state.value = state.value.copy(colorScheme = name)
    }

    override suspend fun setThemeMode(mode: ThemeMode) {
        state.value = state.value.copy(themeMode = mode)
    }
}
