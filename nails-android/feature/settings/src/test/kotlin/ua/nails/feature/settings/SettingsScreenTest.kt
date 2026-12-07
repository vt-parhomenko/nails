package ua.nails.feature.settings

import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertIsNotSelected
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.Appearance
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.model.ThemeMode
import ua.nails.core.testing.FakeAppearanceRepository
import ua.nails.core.testing.FakeProfileRepository
import ua.nails.core.testing.FakeStatsRepository
import ua.nails.core.testing.FakeVoicePreferencesRepository
import ua.nails.core.testing.MainDispatcherRule

/** «Налаштування» → «Оформлення» (plan 1.4.12) on Robolectric SDK 36. */
@RunWith(RobolectricTestRunner::class)
class SettingsScreenTest {
    @get:Rule(order = 0)
    val main = MainDispatcherRule()

    @get:Rule(order = 1)
    val compose = createComposeRule()

    @Test
    fun newUserSeesVioletAsTheSystemSays() = runTest {
        val viewModel = SettingsViewModel(FakeAppearanceRepository(), FakeVoicePreferencesRepository(), FakeStatsRepository(), FakeProfileRepository())
        compose.setContent {
            val state by viewModel.state.collectAsState()
            NailsTheme { SettingsScreen(state = state, onColorScheme = viewModel::selectColorScheme, onThemeMode = viewModel::selectThemeMode) }
        }

        // «Режим роботи» of the owner comes first: the schemes are further down the list.
        for ((key, label) in listOf("violet" to "Фіолетова", "pink" to "Рожева", "blue" to "Синя", "green" to "Зелена", "neutral" to "Сіра")) {
            compose.onNodeWithTag(TAG_SETTINGS_LIST).performScrollToNode(hasTestTag(TAG_SCHEME_PREFIX + key))
            compose.onNodeWithText(label).assertExists()
            if (key == "violet") {
                compose.onNodeWithTag(TAG_SCHEME_PREFIX + key).assertIsSelected()
            } else {
                compose.onNodeWithTag(TAG_SCHEME_PREFIX + key).assertIsNotSelected()
            }
        }
        compose.onNodeWithTag(TAG_SETTINGS_LIST).performScrollToNode(hasTestTag(TAG_MODE_PREFIX + "system"))
        compose.onNodeWithTag(TAG_MODE_PREFIX + "system").assertIsSelected()
    }

    @Test
    fun choiceIsStoredAndShownAtOnce() = runTest {
        val repository = FakeAppearanceRepository()
        val viewModel = SettingsViewModel(repository, FakeVoicePreferencesRepository(), FakeStatsRepository(), FakeProfileRepository())
        compose.setContent {
            val state by viewModel.state.collectAsState()
            // The screen sits in the theme it changes, as in the app.
            val appearance = state.appearance ?: Appearance()
            NailsTheme(colorScheme = appearance.colorScheme, darkTheme = appearance.themeMode == ThemeMode.Dark) {
                SettingsScreen(state = state, onColorScheme = viewModel::selectColorScheme, onThemeMode = viewModel::selectThemeMode)
            }
        }

        compose.onNodeWithTag(TAG_SETTINGS_LIST).performScrollToNode(hasTestTag(TAG_SCHEME_PREFIX + "green"))
        compose.onNodeWithTag(TAG_SCHEME_PREFIX + "green").performClick()
        compose.onNodeWithTag(TAG_SETTINGS_LIST).performScrollToNode(hasTestTag(TAG_MODE_PREFIX + "dark"))
        compose.onNodeWithTag(TAG_MODE_PREFIX + "dark").performClick()

        assertEquals(Appearance(ColorSchemeName.Green, ThemeMode.Dark), repository.appearance.first())
        compose.onNodeWithTag(TAG_MODE_PREFIX + "dark").assertIsSelected()
        compose.onNodeWithTag(TAG_SETTINGS_LIST).performScrollToNode(hasTestTag(TAG_SCHEME_PREFIX + "green"))
        compose.onNodeWithTag(TAG_SCHEME_PREFIX + "green").assertIsSelected()
        compose.onNodeWithTag(TAG_SCHEME_PREFIX + "violet").assertIsNotSelected()
    }
}
