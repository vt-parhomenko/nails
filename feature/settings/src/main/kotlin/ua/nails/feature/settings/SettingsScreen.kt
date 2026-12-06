package ua.nails.feature.settings

import android.content.ActivityNotFoundException
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.provider.Settings
import androidx.annotation.StringRes
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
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
import androidx.compose.material.icons.filled.Face
import androidx.compose.material.icons.filled.Notifications
import androidx.compose.material.icons.filled.Person
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.ListItem
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.tooling.preview.Preview
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.designsystem.theme.isDarkTheme
import ua.nails.core.designsystem.theme.nailsColorScheme
import ua.nails.core.model.Appearance
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.model.CreditState
import ua.nails.core.model.CreditUsage
import ua.nails.core.model.MicPressMode
import ua.nails.core.model.SpeechRecognition
import ua.nails.core.model.TenantMode
import ua.nails.core.model.ThemeMode
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.form.FormSectionTitle
import ua.nails.core.ui.form.RadioRow
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.navigation.ProfileKey
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.tenant.LocalTenantUi

@Composable
fun SettingsRoute(viewModel: SettingsViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    val context = LocalContext.current
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { }
    }
    SettingsScreen(
        state = state,
        effects = viewModel.effects,
        onBack = { navigator.goBack() },
        onMode = viewModel::selectMode,
        onOpenStaff = { navigator.navigate(StaffListKey) },
        onColorScheme = viewModel::selectColorScheme,
        onThemeMode = viewModel::selectThemeMode,
        onOpenProfile = { navigator.navigate(ProfileKey) },
        onOpenNotifications = { context.openNotificationSettings() },
        onRecognition = viewModel::selectRecognition,
        onPressMode = viewModel::selectPressMode,
    )
}

/**
 * «Налаштування» (architecture 10.4): «Профіль»; «Оформлення» (plan 1.4.12) — one of the color schemes and light / dark
 * / as the system, applied at once to the whole app; «Голос» — server or Android recognition, hold or tap (kept on the
 * device for the voice layer of milestone 1.6); «Сповіщення» — the system settings of the app; the credits left for AI
 * and SMS in percent; for the owner «Режим роботи» solo / studio (ТЗ «соло майстер / салон») and, in a studio, «Майстри».
 * Standard rows (architecture 1.5).
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun SettingsScreen(
    state: SettingsUiState,
    effects: Flow<SettingsEffect> = emptyFlow(),
    onBack: () -> Unit = {},
    onMode: (TenantMode) -> Unit = {},
    onOpenStaff: () -> Unit = {},
    onColorScheme: (ColorSchemeName) -> Unit = {},
    onThemeMode: (ThemeMode) -> Unit = {},
    onOpenProfile: () -> Unit = {},
    onOpenNotifications: () -> Unit = {},
    onRecognition: (SpeechRecognition) -> Unit = {},
    onPressMode: (MicPressMode) -> Unit = {},
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val tenantUi = LocalTenantUi.current
    val network = LocalNetworkStatus.current
    LaunchedEffect(effects) {
        effects.collect { effect ->
            val text = when (effect) {
                is SettingsEffect.ModeChanged -> resources.getString(
                    if (effect.mode == TenantMode.Studio) R.string.settings_mode_changed_studio else R.string.settings_mode_changed_solo,
                )
                is SettingsEffect.ShowError -> resources.getString(effect.error.message)
                is SettingsEffect.ShowText -> effect.text
            }
            snackbars.showSnackbar(text)
        }
    }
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
        snackbarHost = { SnackbarHost(snackbars) },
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
            item {
                ListItem(
                    modifier = Modifier.clickable(onClick = onOpenProfile).testTag(TAG_SETTINGS_PROFILE),
                    leadingContent = { Icon(Icons.Filled.Person, contentDescription = null) },
                    supportingContent = { Text(stringResource(R.string.settings_profile_hint)) },
                ) { Text(stringResource(R.string.profile_title)) }
            }
            state.usage?.let { usage -> item { CreditsRow(usage) } }
            if (tenantUi.isOwner) {
                item { Section(R.string.settings_work) }
                items(TenantMode.entries, key = { "tenant-mode-${it.apiValue}" }) { mode ->
                    RadioRow(
                        title = stringResource(mode.label()),
                        subtitle = stringResource(mode.hint()),
                        selected = mode == tenantUi.mode,
                        onSelect = { if (mode != tenantUi.mode) onMode(mode) },
                        enabled = network.canEdit && !state.isModeSaving,
                        modifier = row.testTag(TAG_TENANT_MODE_PREFIX + mode.apiValue),
                    )
                }
                if (tenantUi.showsStudioControls) {
                    item {
                        ListItem(
                            modifier = Modifier.clickable(onClick = onOpenStaff).testTag(TAG_SETTINGS_STAFF),
                            leadingContent = { Icon(Icons.Filled.Face, contentDescription = null) },
                            supportingContent = { Text(stringResource(R.string.settings_staff_hint)) },
                        ) { Text(stringResource(R.string.staff_title)) }
                    }
                }
                item {
                    FormHint(
                        text = stringResource(R.string.settings_mode_hint),
                        modifier = Modifier.padding(horizontal = NailsTheme.spacing.medium, vertical = NailsTheme.spacing.small),
                    )
                }
            }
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
            item { Section(R.string.settings_notifications) }
            item {
                ListItem(
                    modifier = Modifier.clickable(onClick = onOpenNotifications).testTag(TAG_SETTINGS_NOTIFICATIONS),
                    leadingContent = { Icon(Icons.Filled.Notifications, contentDescription = null) },
                    supportingContent = { Text(stringResource(R.string.settings_notifications_hint)) },
                ) { Text(stringResource(R.string.settings_notifications_system)) }
            }
            item { Section(R.string.settings_voice) }
            item { Subtitle(R.string.settings_voice_recognition) }
            items(SpeechRecognition.entries, key = { "recognition-${it.key}" }) { recognition ->
                RadioRow(
                    title = stringResource(recognition.label()),
                    subtitle = stringResource(recognition.hint()),
                    selected = recognition == state.voice.recognition,
                    onSelect = { onRecognition(recognition) },
                    modifier = row.testTag(TAG_RECOGNITION_PREFIX + recognition.key),
                )
            }
            item { Subtitle(R.string.settings_voice_press) }
            items(MicPressMode.entries, key = { "press-${it.key}" }) { mode ->
                RadioRow(
                    title = stringResource(mode.label()),
                    subtitle = mode.hint()?.let { stringResource(it) },
                    selected = mode == state.voice.pressMode,
                    onSelect = { onPressMode(mode) },
                    modifier = row.testTag(TAG_PRESS_PREFIX + mode.key),
                )
            }
            item {
                FormHint(
                    text = stringResource(R.string.settings_voice_hint),
                    modifier = Modifier.padding(horizontal = NailsTheme.spacing.medium, vertical = NailsTheme.spacing.small),
                )
            }
        }
    }
}

/** What is left of this month's credits for AI and SMS: percent only, never sums (ТЗ «Білінг»). */
@Composable
private fun CreditsRow(usage: CreditUsage) {
    ListItem(
        modifier = Modifier.testTag(TAG_SETTINGS_CREDITS),
        overlineContent = { Text(stringResource(R.string.credits_title)) },
        supportingContent = {
            Column(verticalArrangement = Arrangement.spacedBy(NailsTheme.spacing.extraSmall)) {
                LinearProgressIndicator(progress = { usage.remainingPercent / PERCENT }, modifier = Modifier.fillMaxWidth())
                Text(creditsText(usage))
            }
        },
    ) { Text(stringResource(R.string.credits_left, usage.remainingPercent)) }
}

@Composable
internal fun creditsText(usage: CreditUsage): String {
    val renews = usage.periodEndsOn?.plusDays(1)?.let { UkFormats.dayMonth(it, LocalDate.now()) }
    val state = when (usage.state) {
        CreditState.Ok -> if (renews != null) stringResource(R.string.credits_ok, renews) else stringResource(R.string.credits_ok_plain)
        CreditState.Low, CreditState.Critical -> stringResource(R.string.credits_low)
        CreditState.Exhausted -> if (renews != null) stringResource(R.string.credits_exhausted, renews) else stringResource(R.string.credits_exhausted_plain)
    }
    return if (usage.aiDailyLimitReached) state + " " + stringResource(R.string.credits_daily_limit) else state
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
private fun TenantMode.label(): Int = when (this) {
    TenantMode.Solo -> R.string.settings_mode_solo
    TenantMode.Studio -> R.string.settings_mode_studio
}

@StringRes
private fun TenantMode.hint(): Int = when (this) {
    TenantMode.Solo -> R.string.settings_mode_solo_hint
    TenantMode.Studio -> R.string.settings_mode_studio_hint
}

@StringRes
internal fun ThemeMode.label(): Int = when (this) {
    ThemeMode.System -> R.string.theme_mode_system
    ThemeMode.Light -> R.string.theme_mode_light
    ThemeMode.Dark -> R.string.theme_mode_dark
}

@StringRes
private fun SpeechRecognition.label(): Int = when (this) {
    SpeechRecognition.Server -> R.string.voice_recognition_server
    SpeechRecognition.Device -> R.string.voice_recognition_device
}

@StringRes
private fun SpeechRecognition.hint(): Int = when (this) {
    SpeechRecognition.Server -> R.string.voice_recognition_server_hint
    SpeechRecognition.Device -> R.string.voice_recognition_device_hint
}

@StringRes
private fun MicPressMode.label(): Int = when (this) {
    MicPressMode.Hold -> R.string.voice_press_hold
    MicPressMode.Toggle -> R.string.voice_press_toggle
}

@StringRes
private fun MicPressMode.hint(): Int? = when (this) {
    MicPressMode.Hold -> null
    MicPressMode.Toggle -> R.string.voice_press_toggle_hint
}

/** The system screen of this app's notifications (channels come with push, plan 1.4.6). */
private fun Context.openNotificationSettings() {
    val intent = Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS)
        .putExtra(Settings.EXTRA_APP_PACKAGE, packageName)
        .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
    try {
        startActivity(intent)
    } catch (_: ActivityNotFoundException) {
        startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", packageName, null)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
    }
}

private const val PERCENT = 100f

/** Test tags (public: the app's wiring test switches the scheme through them). */
const val TAG_SETTINGS_LIST = "settings_list"
const val TAG_SCHEME_PREFIX = "settings_scheme_"
const val TAG_MODE_PREFIX = "settings_mode_"
const val TAG_SETTINGS_PROFILE = "settings_profile"
const val TAG_SETTINGS_CREDITS = "settings_credits"
const val TAG_SETTINGS_NOTIFICATIONS = "settings_notifications"
const val TAG_RECOGNITION_PREFIX = "settings_recognition_"
const val TAG_PRESS_PREFIX = "settings_press_"
const val TAG_TENANT_MODE_PREFIX = "settings_tenant_mode_"
const val TAG_SETTINGS_STAFF = "settings_staff"

@Preview(showBackground = true)
@Composable
private fun SettingsScreenPreview() {
    NailsTheme {
        SettingsScreen(state = SettingsUiState(Appearance()))
    }
}
