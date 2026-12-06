package ua.nails.feature.clients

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
import androidx.compose.material.icons.filled.Close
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
import androidx.compose.ui.text.input.KeyboardType
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.UaPhone
import ua.nails.core.ui.error.text
import ua.nails.core.ui.navigation.ClientKey
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner

@Composable
fun ClientFormRoute(key: ClientFormKey) {
    val viewModel = hiltViewModel<ClientFormViewModel, ClientFormViewModel.Factory>(creationCallback = { it.create(key) })
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    ClientFormScreen(
        state = state,
        effects = viewModel.effects,
        onClose = { navigator.goBack() },
        onSaved = { id, isNew ->
            navigator.goBack()
            // A new client opens its card; an edit returns to the card it came from.
            if (isNew) navigator.navigate(ClientKey(id))
        },
        onRetry = viewModel::load,
        onNameChange = viewModel::onNameChange,
        onPhoneChange = viewModel::onPhoneChange,
        onNotesChange = viewModel::onNotesChange,
        onSave = viewModel::save,
    )
}

/** New client or edit (architecture 10.4): three fields and one button at the bottom. Saving needs the server. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ClientFormScreen(
    state: ClientFormUiState,
    effects: Flow<ClientFormEffect> = emptyFlow(),
    onClose: () -> Unit = {},
    onSaved: (String, Boolean) -> Unit = { _, _ -> },
    onRetry: () -> Unit = {},
    onNameChange: (String) -> Unit = {},
    onPhoneChange: (String) -> Unit = {},
    onNotesChange: (String) -> Unit = {},
    onSave: () -> Unit = {},
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val spacing = NailsTheme.spacing
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                is ClientFormEffect.Saved -> onSaved(effect.clientId, effect.isNew)
                is ClientFormEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
                is ClientFormEffect.ShowText -> snackbars.showSnackbar(effect.text)
            }
        }
    }
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = onClose) { Icon(Icons.Filled.Close, contentDescription = stringResource(R.string.form_close)) }
                },
                title = { Text(stringResource(if (state.isNew) R.string.client_form_new_title else R.string.client_form_edit_title)) },
            )
        },
        bottomBar = {
            Surface(color = MaterialTheme.colorScheme.surfaceContainer) {
                Button(
                    onClick = onSave,
                    enabled = network.canEdit && state.canSave,
                    modifier = Modifier
                        .fillMaxWidth()
                        .padding(spacing.medium)
                        .testTag(TAG_CLIENT_SAVE),
                ) {
                    if (state.isSaving) ButtonProgress() else Text(stringResource(if (state.isNew) R.string.client_form_create else R.string.action_save))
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
                state.loadError != null -> StateMessage(
                    text = state.loadError.text(),
                    actionLabel = stringResource(R.string.clients_retry),
                    onAction = onRetry,
                )
                else -> Column(
                    modifier = Modifier
                        .fillMaxSize()
                        .verticalScroll(rememberScrollState())
                        .padding(spacing.medium)
                        .widthIn(max = spacing.formMaxWidth)
                        .testTag(TAG_CLIENT_FORM),
                    verticalArrangement = Arrangement.spacedBy(spacing.small),
                ) {
                    OutlinedTextField(
                        value = state.name,
                        onValueChange = { if (it.length <= ClientFormUiState.NAME_MAX_LENGTH) onNameChange(it) },
                        label = { Text(stringResource(R.string.client_form_name)) },
                        isError = state.fieldErrors[ClientField.Name] != null,
                        supportingText = state.fieldErrors[ClientField.Name]?.let { { Text(it) } },
                        singleLine = true,
                        keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.Words),
                        modifier = Modifier
                            .fillMaxWidth()
                            .testTag(TAG_CLIENT_NAME),
                    )
                    OutlinedTextField(
                        value = state.phone,
                        onValueChange = onPhoneChange,
                        label = { Text(stringResource(R.string.client_form_phone)) },
                        prefix = { Text(UaPhone.COUNTRY_PREFIX) },
                        isError = !state.phoneIsValid || state.fieldErrors[ClientField.Phone] != null,
                        supportingText = {
                            Text(
                                state.fieldErrors[ClientField.Phone]
                                    ?: stringResource(if (state.phoneIsValid) R.string.client_form_phone_hint else R.string.client_form_phone_invalid),
                            )
                        },
                        singleLine = true,
                        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Phone),
                        modifier = Modifier
                            .fillMaxWidth()
                            .testTag(TAG_CLIENT_PHONE),
                    )
                    OutlinedTextField(
                        value = state.notes,
                        onValueChange = { if (it.length <= ClientFormUiState.NOTES_MAX_LENGTH) onNotesChange(it) },
                        label = { Text(stringResource(R.string.client_notes)) },
                        placeholder = { Text(stringResource(R.string.client_form_notes_hint)) },
                        isError = state.fieldErrors[ClientField.Notes] != null,
                        supportingText = state.fieldErrors[ClientField.Notes]?.let { { Text(it) } },
                        minLines = 3,
                        modifier = Modifier
                            .fillMaxWidth()
                            .testTag(TAG_CLIENT_NOTES),
                    )
                }
            }
        }
    }
}

internal const val TAG_CLIENT_FORM = "client_form"
internal const val TAG_CLIENT_NAME = "client_form_name"
internal const val TAG_CLIENT_PHONE = "client_form_phone"
internal const val TAG_CLIENT_NOTES = "client_form_notes"
internal const val TAG_CLIENT_SAVE = "client_form_save"
