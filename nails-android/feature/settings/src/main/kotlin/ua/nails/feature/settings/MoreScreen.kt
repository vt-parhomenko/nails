package ua.nails.feature.settings

import androidx.annotation.StringRes
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ExitToApp
import androidx.compose.material.icons.automirrored.filled.List
import androidx.compose.material.icons.filled.AccountCircle
import androidx.compose.material.icons.filled.Build
import androidx.compose.material.icons.filled.DateRange
import androidx.compose.material.icons.filled.Home
import androidx.compose.material.icons.filled.Person
import androidx.compose.material.icons.filled.Settings
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.ListItem
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.tooling.preview.Preview
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.navigation3.runtime.NavKey
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.icon.NailsIcons
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.UaPhone
import ua.nails.core.ui.navigation.BookingRulesKey
import ua.nails.core.ui.navigation.LandingKey
import ua.nails.core.ui.navigation.ProfileKey
import ua.nails.core.ui.navigation.StatsKey
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.navigation.ServicesKey
import ua.nails.core.ui.navigation.WorkScheduleKey

@Composable
fun MoreRoute(viewModel: MoreViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    MoreScreen(state = state, onSignOut = viewModel::signOut, onOpen = navigator::navigate)
}

/**
 * "Ще": the account, «Статистика» (plan 1.4.5), how the work is set up — services, working schedule, booking rules
 * (plan 1.4.4) — the master's page and profile (plan 1.4.5), «Налаштування» (plans 1.4.12, 1.4.5) and sign-out.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun MoreScreen(state: MoreUiState, onSignOut: () -> Unit, onOpen: (NavKey) -> Unit = {}) {
    var confirmSignOut by rememberSaveable { mutableStateOf(false) }
    Scaffold(topBar = { TopAppBar(title = { Text(stringResource(R.string.more_title)) }) }) { padding ->
        LazyColumn(
            modifier = Modifier
                .padding(padding)
                .fillMaxSize()
                .testTag(TAG_MORE_LIST),
        ) {
            item {
                ListItem(
                    leadingContent = { Icon(Icons.Filled.AccountCircle, contentDescription = null) },
                    overlineContent = { Text(stringResource(state.roleLabel())) },
                    supportingContent = accountDetails(state)?.let { details -> { Text(details) } },
                ) {
                    Text(state.tenantName ?: stringResource(R.string.more_account_fallback))
                }
            }
            item { HorizontalDivider() }
            item { SetupItem(NailsIcons.BarChart, R.string.more_stats, R.string.more_stats_hint, TAG_MORE_STATS) { onOpen(StatsKey) } }
            item { HorizontalDivider() }
            item { SetupItem(Icons.AutoMirrored.Filled.List, R.string.more_services, R.string.more_services_hint, TAG_MORE_SERVICES) { onOpen(ServicesKey) } }
            item { SetupItem(Icons.Filled.DateRange, R.string.more_schedule, R.string.more_schedule_hint, TAG_MORE_SCHEDULE) { onOpen(WorkScheduleKey) } }
            item { SetupItem(Icons.Filled.Settings, R.string.more_rules, R.string.more_rules_hint, TAG_MORE_RULES) { onOpen(BookingRulesKey) } }
            item { HorizontalDivider() }
            item { SetupItem(Icons.Filled.Home, R.string.more_landing, R.string.more_landing_hint, TAG_MORE_LANDING) { onOpen(LandingKey) } }
            item { SetupItem(Icons.Filled.Person, R.string.more_profile, R.string.more_profile_hint, TAG_MORE_PROFILE) { onOpen(ProfileKey) } }
            item { SetupItem(Icons.Filled.Build, R.string.more_settings, R.string.more_settings_hint, TAG_MORE_SETTINGS) { onOpen(SettingsKey) } }
            item { HorizontalDivider() }
            item {
                ListItem(
                    modifier = Modifier
                        .clickable(enabled = !state.isSigningOut) { confirmSignOut = true }
                        .testTag(TAG_SIGN_OUT),
                    leadingContent = {
                        if (state.isSigningOut) ButtonProgress() else Icon(Icons.AutoMirrored.Filled.ExitToApp, contentDescription = null)
                    },
                ) {
                    Text(stringResource(R.string.more_sign_out))
                }
            }
            item {
                Text(
                    text = stringResource(R.string.more_version, state.versionName, state.versionCode),
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier.padding(horizontal = NailsTheme.spacing.medium, vertical = NailsTheme.spacing.small),
                )
            }
        }
    }
    if (confirmSignOut) {
        AlertDialog(
            onDismissRequest = { confirmSignOut = false },
            title = { Text(stringResource(R.string.more_sign_out_title)) },
            text = { Text(stringResource(R.string.more_sign_out_text)) },
            confirmButton = {
                TextButton(
                    onClick = {
                        confirmSignOut = false
                        onSignOut()
                    },
                    modifier = Modifier.testTag(TAG_SIGN_OUT_CONFIRM),
                ) { Text(stringResource(R.string.more_sign_out)) }
            },
            dismissButton = {
                TextButton(onClick = { confirmSignOut = false }) { Text(stringResource(R.string.more_cancel)) }
            },
        )
    }
}

@Composable
private fun SetupItem(icon: ImageVector, @StringRes title: Int, @StringRes hint: Int, tag: String, onClick: () -> Unit) {
    ListItem(
        modifier = Modifier
            .clickable(onClick = onClick)
            .testTag(tag),
        leadingContent = { Icon(icon, contentDescription = null) },
        supportingContent = { Text(stringResource(hint)) },
    ) {
        Text(stringResource(title))
    }
}

private fun MoreUiState.roleLabel(): Int = when {
    role == MembershipRole.Owner && isStudio -> R.string.more_role_studio_owner
    role == MembershipRole.Owner -> R.string.more_role_owner
    else -> R.string.more_role_master
}

private fun accountDetails(state: MoreUiState): String? =
    listOfNotNull(state.userName?.takeIf { it.isNotBlank() }, state.userPhone?.let(UaPhone::display))
        .joinToString(" · ")
        .ifEmpty { null }

/** Test tags (public: the app's wiring test signs out through them). */
const val TAG_SIGN_OUT = "more_sign_out"
const val TAG_SIGN_OUT_CONFIRM = "more_sign_out_confirm"
const val TAG_MORE_LIST = "more_list"
const val TAG_MORE_SERVICES = "more_services"
const val TAG_MORE_SCHEDULE = "more_schedule"
const val TAG_MORE_RULES = "more_rules"
const val TAG_MORE_SETTINGS = "more_settings"
const val TAG_MORE_STATS = "more_stats"
const val TAG_MORE_LANDING = "more_landing"
const val TAG_MORE_PROFILE = "more_profile"

@Preview(showBackground = true)
@Composable
private fun MoreScreenPreview() {
    NailsTheme {
        MoreScreen(
            state = MoreUiState(
                tenantName = "Майстер Альфа",
                userName = "Олена",
                userPhone = "+380671234567",
                role = MembershipRole.Owner,
                versionName = "0.1.0",
                versionCode = 1,
            ),
            onSignOut = {},
        )
    }
}
