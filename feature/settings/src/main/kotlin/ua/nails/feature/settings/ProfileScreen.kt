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
import ua.nails.core.model.AddressPrecision
import ua.nails.core.ui.error.text
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.form.FormSectionTitle
import ua.nails.core.ui.form.RadioRow
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner
import ua.nails.core.ui.tenant.LocalTenantUi

@Composable
fun ProfileRoute(viewModel: ProfileViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    ProfileScreen(
        state = state,
        effects = viewModel.effects,
        actions = ProfileActions(
            onBack = { navigator.goBack() },
            onRetry = viewModel::load,
            onName = viewModel::onName,
            onCity = viewModel::onCity,
            onAddress = viewModel::onAddress,
            onPrecision = viewModel::onPrecision,
            onPhone = viewModel::onPhone,
            onInstagram = viewModel::onInstagram,
            onViber = viewModel::onViber,
            onSave = viewModel::save,
        ),
    )
}

class ProfileActions(
    val onBack: () -> Unit = {},
    val onRetry: () -> Unit = {},
    val onName: (String) -> Unit = {},
    val onCity: (String) -> Unit = {},
    val onAddress: (String) -> Unit = {},
    val onPrecision: (AddressPrecision) -> Unit = {},
    val onPhone: (String) -> Unit = {},
    val onInstagram: (String) -> Unit = {},
    val onViber: (String) -> Unit = {},
    val onSave: () -> Unit = {},
)

/**
 * «Профіль» (architecture 10.4): what clients see about the master on the landing, the booking page and in
 * «Поділитись». Standard text fields and radio rows, one button at the bottom; a studio master only reads it.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ProfileScreen(state: ProfileUiState, effects: Flow<ProfileEffect> = emptyFlow(), actions: ProfileActions = ProfileActions()) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val canChange = LocalTenantUi.current.isOwner
    val spacing = NailsTheme.spacing
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                ProfileEffect.Saved -> snackbars.showSnackbar(resources.getString(R.string.profile_saved))
                is ProfileEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
                is ProfileEffect.ShowText -> snackbars.showSnackbar(effect.text)
            }
        }
    }
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = actions.onBack) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.back)) }
                },
                title = { Text(stringResource(R.string.profile_title)) },
            )
        },
        bottomBar = {
            if (canChange) {
                Surface(color = MaterialTheme.colorScheme.surfaceContainer) {
                    Button(
                        onClick = actions.onSave,
                        enabled = network.canEdit && state.canSave,
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(spacing.medium)
                            .testTag(TAG_PROFILE_SAVE),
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
                else -> ProfileForm(state, actions, enabled = canChange && network.canEdit, canChange = canChange)
            }
        }
    }
}

@Composable
private fun ProfileForm(state: ProfileUiState, actions: ProfileActions, enabled: Boolean, canChange: Boolean) {
    val spacing = NailsTheme.spacing
    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(horizontal = spacing.medium, vertical = spacing.small)
            .widthIn(max = spacing.formMaxWidth)
            .testTag(TAG_PROFILE_FORM),
        verticalArrangement = Arrangement.spacedBy(spacing.small),
    ) {
        if (!canChange) FormHint(stringResource(R.string.profile_owner_only))
        ProfileTextField(
            value = state.name,
            onValueChange = actions.onName,
            label = R.string.profile_name,
            error = state.fieldErrors[ProfileField.Name],
            hint = R.string.profile_name_hint,
            enabled = enabled,
            capitalization = KeyboardCapitalization.Words,
            tag = TAG_PROFILE_NAME,
        )
        FormSectionTitle(stringResource(R.string.profile_address_section))
        ProfileTextField(state.city, actions.onCity, R.string.profile_city, state.fieldErrors[ProfileField.City], enabled = enabled, capitalization = KeyboardCapitalization.Words, tag = TAG_PROFILE_CITY)
        ProfileTextField(state.address, actions.onAddress, R.string.profile_address, state.fieldErrors[ProfileField.Address], hint = R.string.profile_address_hint, enabled = enabled, capitalization = KeyboardCapitalization.Sentences, tag = TAG_PROFILE_ADDRESS)
        RadioRow(
            title = stringResource(R.string.profile_precision_exact),
            subtitle = stringResource(R.string.profile_precision_exact_hint),
            selected = state.precision == AddressPrecision.Exact,
            onSelect = { actions.onPrecision(AddressPrecision.Exact) },
            enabled = enabled,
            modifier = Modifier.testTag(TAG_PROFILE_PRECISION_EXACT),
        )
        RadioRow(
            title = stringResource(R.string.profile_precision_district),
            subtitle = stringResource(R.string.profile_precision_district_hint),
            selected = state.precision == AddressPrecision.District,
            onSelect = { actions.onPrecision(AddressPrecision.District) },
            enabled = enabled,
            modifier = Modifier.testTag(TAG_PROFILE_PRECISION_DISTRICT),
        )
        state.fieldErrors[ProfileField.Precision]?.let { Text(it, color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall) }
        FormSectionTitle(stringResource(R.string.profile_contacts_section))
        ProfileTextField(state.phone, actions.onPhone, R.string.profile_phone, state.fieldErrors[ProfileField.Phone], hint = R.string.profile_phone_hint, enabled = enabled, keyboardType = KeyboardType.Phone, tag = TAG_PROFILE_PHONE)
        ProfileTextField(state.instagram, actions.onInstagram, R.string.profile_instagram, state.fieldErrors[ProfileField.Instagram], hint = R.string.profile_instagram_hint, enabled = enabled, keyboardType = KeyboardType.Uri, tag = TAG_PROFILE_INSTAGRAM)
        ProfileTextField(state.viber, actions.onViber, R.string.profile_viber, state.fieldErrors[ProfileField.Viber], hint = R.string.profile_viber_hint, enabled = enabled, keyboardType = KeyboardType.Uri, tag = TAG_PROFILE_VIBER)
        FormHint(stringResource(R.string.profile_public_hint))
    }
}

@Composable
private fun ProfileTextField(
    value: String,
    onValueChange: (String) -> Unit,
    label: Int,
    error: String?,
    hint: Int? = null,
    enabled: Boolean,
    capitalization: KeyboardCapitalization = KeyboardCapitalization.None,
    keyboardType: KeyboardType = KeyboardType.Text,
    tag: String,
) {
    OutlinedTextField(
        value = value,
        onValueChange = onValueChange,
        label = { Text(stringResource(label)) },
        isError = error != null,
        supportingText = (error ?: hint?.let { stringResource(it) })?.let { { Text(it) } },
        singleLine = true,
        enabled = enabled,
        keyboardOptions = KeyboardOptions(capitalization = capitalization, keyboardType = keyboardType, autoCorrectEnabled = false),
        modifier = Modifier
            .fillMaxWidth()
            .testTag(tag),
    )
}

const val TAG_PROFILE_FORM = "profile_form"
const val TAG_PROFILE_SAVE = "profile_save"
const val TAG_PROFILE_NAME = "profile_name"
const val TAG_PROFILE_CITY = "profile_city"
const val TAG_PROFILE_ADDRESS = "profile_address"
const val TAG_PROFILE_PRECISION_EXACT = "profile_precision_exact"
const val TAG_PROFILE_PRECISION_DISTRICT = "profile_precision_district"
const val TAG_PROFILE_PHONE = "profile_phone"
const val TAG_PROFILE_INSTAGRAM = "profile_instagram"
const val TAG_PROFILE_VIBER = "profile_viber"

@Preview(showBackground = true)
@Composable
private fun ProfileScreenPreview() {
    NailsTheme {
        ProfileScreen(
            state = ProfileUiState(isLoading = false, name = "Демо-майстер", city = "Київ", address = "вул. Хрещатик, 1", instagram = "demo.nails"),
        )
    }
}
