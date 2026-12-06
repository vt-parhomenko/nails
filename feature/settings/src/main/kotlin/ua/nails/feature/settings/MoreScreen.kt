package ua.nails.feature.settings

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ExitToApp
import androidx.compose.material.icons.filled.AccountCircle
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
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.tooling.preview.Preview
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.UaPhone

@Composable
fun MoreRoute(viewModel: MoreViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    MoreScreen(state = state, onSignOut = viewModel::signOut)
}

/** "Ще": account and sign-out now; profile, settings and the rest come in plan 1.4.4, 1.4.5 and 1.4.10. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun MoreScreen(state: MoreUiState, onSignOut: () -> Unit) {
    var confirmSignOut by rememberSaveable { mutableStateOf(false) }
    Scaffold(topBar = { TopAppBar(title = { Text(stringResource(R.string.more_title)) }) }) { padding ->
        LazyColumn(
            modifier = Modifier
                .padding(padding)
                .fillMaxSize(),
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
