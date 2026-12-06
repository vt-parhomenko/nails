package ua.nails.feature.settings

import androidx.annotation.StringRes
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.tooling.preview.Preview
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.designsystem.theme.isDarkTheme
import ua.nails.core.designsystem.theme.nailsColorScheme
import ua.nails.core.model.Appearance
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.model.ThemeMode
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.form.FormSectionTitle
import ua.nails.core.ui.form.RadioRow
import ua.nails.core.ui.navigation.LocalNavigator

@Composable
fun SettingsRoute(viewModel: SettingsViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    SettingsScreen(
        state = state,
        onBack = { navigator.goBack() },
        onColorScheme = viewModel::selectColorScheme,
        onThemeMode = viewModel::selectThemeMode,
    )
}

/**
 * «Налаштування» → «Оформлення» (plan 1.4.12): one of the color schemes and light / dark / as the system. Standard
 * radio rows (architecture 1.5); a choice applies at once to the whole app, this screen included.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun SettingsScreen(
    state: SettingsUiState,
    onBack: () -> Unit = {},
    onColorScheme: (ColorSchemeName) -> Unit = {},
    onThemeMode: (ThemeMode) -> Unit = {},
) {
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = onBack) {
                        Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.back))
                    }
                },
                title = { Text(stringResource(R.string.settings_title)) },
            )
        },
    ) { padding ->
        val appearance = state.appearance
        if (appearance == null) {
            Box(Modifier.padding(padding).fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
            return@Scaffold
        }
        val dark = appearance.themeMode.isDarkTheme()
        val spacing = NailsTheme.spacing
        val row = Modifier
            .widthIn(max = spacing.formMaxWidth)
            .padding(horizontal = spacing.small)
        LazyColumn(
            modifier = Modifier
                .padding(padding)
                .fillMaxSize()
                .testTag(TAG_SETTINGS_LIST),
        ) {
            item { Section(R.string.settings_appearance) }
            item { Subtitle(R.string.settings_color_scheme) }
            items(ColorSchemeName.entries, key = { it.key }) { name ->
                RadioRow(
                    title = stringResource(name.label()),
                    selected = name == appearance.colorScheme,
                    onSelect = { onColorScheme(name) },
                    modifier = row.testTag(TAG_SCHEME_PREFIX + name.key),
                    leading = {
                        // A sample of the scheme in the current mode: its primary color, straight from the theme module.
                        Box(
                            Modifier
                                .size(NailsTheme.spacing.swatchSize)
                                .background(nailsColorScheme(name, dark).primary, CircleShape),
                        )
                    },
                )
            }
            item { Subtitle(R.string.settings_theme_mode) }
            items(ThemeMode.entries, key = { it.key }) { mode ->
                RadioRow(
                    title = stringResource(mode.label()),
                    selected = mode == appearance.themeMode,
                    onSelect = { onThemeMode(mode) },
                    modifier = row.testTag(TAG_MODE_PREFIX + mode.key),
                )
            }
            item {
                FormHint(
                    text = stringResource(R.string.settings_appearance_hint),
                    modifier = Modifier.padding(horizontal = NailsTheme.spacing.medium, vertical = NailsTheme.spacing.small),
                )
            }
        }
    }
}

@Composable
private fun Section(@StringRes text: Int) {
    FormSectionTitle(text = stringResource(text), modifier = Modifier.padding(horizontal = NailsTheme.spacing.medium))
}

@Composable
private fun Subtitle(@StringRes text: Int) {
    FormHint(
        text = stringResource(text),
        modifier = Modifier.padding(start = NailsTheme.spacing.medium, end = NailsTheme.spacing.medium, top = NailsTheme.spacing.small),
    )
}

@StringRes
internal fun ColorSchemeName.label(): Int = when (this) {
    ColorSchemeName.Violet -> R.string.scheme_violet
    ColorSchemeName.Pink -> R.string.scheme_pink
    ColorSchemeName.Blue -> R.string.scheme_blue
    ColorSchemeName.Green -> R.string.scheme_green
    ColorSchemeName.Neutral -> R.string.scheme_neutral
}

@StringRes
internal fun ThemeMode.label(): Int = when (this) {
    ThemeMode.System -> R.string.theme_mode_system
    ThemeMode.Light -> R.string.theme_mode_light
    ThemeMode.Dark -> R.string.theme_mode_dark
}

/** Test tags (public: the app's wiring test switches the scheme through them). */
const val TAG_SETTINGS_LIST = "settings_list"
const val TAG_SCHEME_PREFIX = "settings_scheme_"
const val TAG_MODE_PREFIX = "settings_mode_"

@Preview(showBackground = true)
@Composable
private fun SettingsScreenPreview() {
    NailsTheme {
        SettingsScreen(state = SettingsUiState(Appearance()))
    }
}
