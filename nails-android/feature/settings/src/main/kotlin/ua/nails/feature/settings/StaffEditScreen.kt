package ua.nails.feature.settings

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.tooling.preview.Preview
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.StaffDetails
import ua.nails.core.ui.error.text
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.form.FormSectionTitle
import ua.nails.core.ui.form.SwitchRow
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner
import ua.nails.core.ui.tenant.LocalTenantUi

@Composable
fun StaffEditRoute(key: StaffEditKey) {
    val viewModel = hiltViewModel<StaffEditViewModel, StaffEditViewModel.Factory>(creationCallback = { it.create(key.staffId) })
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    StaffEditScreen(
        state = state,
        effects = viewModel.effects,
        actions = StaffEditActions(
            onBack = { navigator.goBack() },
            onRetry = viewModel::load,
            onName = viewModel::onName,
            onBio = viewModel::onBio,
            onColor = viewModel::onColor,
            onBookable = viewModel::onBookable,
            onActive = viewModel::onActive,
            onSave = viewModel::save,
        ),
        onSaved = { navigator.goBack() },
    )
}

class StaffEditActions(
    val onBack: () -> Unit = {},
    val onRetry: () -> Unit = {},
    val onName: (String) -> Unit = {},
    val onBio: (String) -> Unit = {},
    val onColor: (String) -> Unit = {},
    val onBookable: (Boolean) -> Unit = {},
    val onActive: (Boolean) -> Unit = {},
    val onSave: () -> Unit = {},
)

/**
 * «Майстер» (architecture 10.4, 10.8): the name clients see, a few words about the master, the calendar color
 * (`#rrggbb`), online booking and work in the studio. Standard fields and switches, one button at the bottom.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun StaffEditScreen(
    state: StaffEditUiState,
    effects: Flow<StaffEditEffect> = emptyFlow(),
    actions: StaffEditActions = StaffEditActions(),
    onSaved: () -> Unit = {},
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val enabled = LocalTenantUi.current.isOwner && network.canEdit && !state.isSaving
    val spacing = NailsTheme.spacing
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                StaffEditEffect.Saved -> onSaved()
                is StaffEditEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
                is StaffEditEffect.ShowText -> snackbars.showSnackbar(effect.text)
            }
        }
    }
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = actions.onBack) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.back)) }
                },
                title = { Text(state.base?.displayName ?: stringResource(R.string.staff_edit_title)) },
            )
        },
        bottomBar = {
            if (state.base != null) {
                Surface(color = MaterialTheme.colorScheme.surfaceContainer) {
                    Button(
                        onClick = actions.onSave,
                        enabled = enabled && state.canSave,
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(spacing.medium)
                            .testTag(TAG_STAFF_SAVE),
                    ) {
                        if (state.isSaving) ButtonProgress() else Text(stringResource(R.string.profile_save))
                    }
                }
            }
        },
        snackbarHost = { SnackbarHost(snackbars) },
    ) { padding ->
        Column(
            Modifier
                .padding(padding)
                .fillMaxSize()
                .imePadding(),
        ) {
            if (!network.isOnline) OfflineBanner(updatedAt = null, zone = ZoneId.systemDefault(), today = LocalDate.now())
            when {
                state.isLoading -> Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                state.loadError != null -> StateMessage(text = state.loadError.text(), actionLabel = stringResource(R.string.share_retry), onAction = actions.onRetry)
                else -> StaffForm(state, actions, enabled)
            }
        }
    }
}

@Composable
private fun StaffForm(state: StaffEditUiState, actions: StaffEditActions, enabled: Boolean) {
    val spacing = NailsTheme.spacing
    val colorError = state.fieldErrors[StaffField.Color] ?: stringResource(R.string.staff_color_invalid).takeIf { !state.colorIsValid }
    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(horizontal = spacing.medium, vertical = spacing.small)
            .widthIn(max = spacing.formMaxWidth)
            .testTag(TAG_STAFF_FORM),
        verticalArrangement = Arrangement.spacedBy(spacing.small),
    ) {
        OutlinedTextField(
            value = state.name,
            onValueChange = actions.onName,
            label = { Text(stringResource(R.string.staff_name)) },
            isError = state.fieldErrors[StaffField.Name] != null,
            supportingText = { Text(state.fieldErrors[StaffField.Name] ?: stringResource(R.string.staff_name_hint)) },
            singleLine = true,
            enabled = enabled,
            keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.Words),
            modifier = Modifier.fillMaxWidth().testTag(TAG_STAFF_NAME),
        )
        OutlinedTextField(
            value = state.bio,
            onValueChange = actions.onBio,
            label = { Text(stringResource(R.string.staff_bio)) },
            isError = state.fieldErrors[StaffField.Bio] != null,
            supportingText = state.fieldErrors[StaffField.Bio]?.let { { Text(it) } },
            minLines = 2,
            enabled = enabled,
            keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.Sentences),
            modifier = Modifier.fillMaxWidth().testTag(TAG_STAFF_BIO),
        )
        OutlinedTextField(
            value = state.color,
            onValueChange = actions.onColor,
            label = { Text(stringResource(R.string.staff_color)) },
            placeholder = { Text(stringResource(R.string.staff_color_placeholder)) },
            leadingIcon = { StaffColor(state.color.takeIf { StaffDetails.isColor(it) }) },
            trailingIcon = if (state.color.isNotEmpty() && enabled) {
                { TextButton(onClick = { actions.onColor("") }, modifier = Modifier.testTag(TAG_STAFF_COLOR_CLEAR)) { Text(stringResource(R.string.staff_color_clear)) } }
            } else {
                null
            },
            isError = colorError != null,
            supportingText = { Text(colorError ?: stringResource(R.string.staff_color_hint)) },
            singleLine = true,
            enabled = enabled,
            modifier = Modifier.fillMaxWidth().testTag(TAG_STAFF_COLOR),
        )
        FormSectionTitle(stringResource(R.string.staff_work_section))
        SwitchRow(
            title = stringResource(R.string.staff_bookable_switch),
            subtitle = stringResource(R.string.staff_bookable_hint),
            checked = state.isBookable,
            onCheckedChange = actions.onBookable,
            enabled = enabled,
            modifier = Modifier.testTag(TAG_STAFF_BOOKABLE),
        )
        SwitchRow(
            title = stringResource(R.string.staff_active_switch),
            subtitle = stringResource(R.string.staff_active_hint),
            checked = state.isActive,
            onCheckedChange = actions.onActive,
            enabled = enabled,
            modifier = Modifier.testTag(TAG_STAFF_ACTIVE),
        )
        state.fieldErrors[StaffField.Active]?.let {
            Text(it, color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall, modifier = Modifier.testTag(TAG_STAFF_ACTIVE_ERROR))
        }
        if (state.base?.hasAccount == false) FormHint(stringResource(R.string.staff_no_account_hint))
    }
}

const val TAG_STAFF_FORM = "staff_form"
const val TAG_STAFF_SAVE = "staff_save"
const val TAG_STAFF_NAME = "staff_name"
const val TAG_STAFF_BIO = "staff_bio"
const val TAG_STAFF_COLOR = "staff_color"
const val TAG_STAFF_COLOR_CLEAR = "staff_color_clear"
const val TAG_STAFF_BOOKABLE = "staff_bookable"
const val TAG_STAFF_ACTIVE = "staff_active"
const val TAG_STAFF_ACTIVE_ERROR = "staff_active_error"

@Preview(showBackground = true)
@Composable
private fun StaffEditScreenPreview() {
    NailsTheme {
        StaffEditScreen(
            state = StaffEditUiState(
                base = StaffDetails("2", "Ірина", null, null, 1, isBookable = true, isActive = true, hasAccount = false, version = 1),
                isLoading = false,
                name = "Ірина",
                color = "#2a62b8",
            ),
        )
    }
}
