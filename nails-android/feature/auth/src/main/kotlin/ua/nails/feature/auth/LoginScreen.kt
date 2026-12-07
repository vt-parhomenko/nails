package ua.nails.feature.auth

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.autofill.ContentType
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentType
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.tooling.preview.Preview
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.UaPhone

@Composable
fun LoginRoute(viewModel: LoginViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    LoginScreen(
        state = state,
        onPhoneChange = viewModel::onPhoneChange,
        onCodeChange = viewModel::onCodeChange,
        onSubmit = viewModel::submit,
    )
}

@Composable
fun LoginScreen(
    state: LoginUiState,
    onPhoneChange: (String) -> Unit,
    onCodeChange: (String) -> Unit,
    onSubmit: () -> Unit,
) {
    val spacing = NailsTheme.spacing
    Scaffold { padding ->
        Box(
            modifier = Modifier
                .fillMaxSize()
                .padding(padding)
                .imePadding()
                .verticalScroll(rememberScrollState()),
            contentAlignment = Alignment.TopCenter,
        ) {
            Column(
                modifier = Modifier
                    .widthIn(max = spacing.formMaxWidth)
                    .fillMaxWidth()
                    .padding(horizontal = spacing.medium, vertical = spacing.extraLarge),
                verticalArrangement = Arrangement.spacedBy(spacing.medium),
            ) {
                Text(stringResource(R.string.login_title), style = MaterialTheme.typography.headlineMedium)
                Text(
                    stringResource(R.string.login_subtitle),
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                OutlinedTextField(
                    value = state.phoneDigits,
                    onValueChange = onPhoneChange,
                    modifier = Modifier
                        .fillMaxWidth()
                        .testTag(TAG_PHONE)
                        .semantics { contentType = ContentType.PhoneNumberNational },
                    label = { Text(stringResource(R.string.login_phone_label)) },
                    prefix = { Text(UaPhone.COUNTRY_PREFIX + " ") },
                    isError = state.phoneInvalid,
                    supportingText = {
                        if (state.phoneInvalid) Text(stringResource(R.string.login_phone_invalid))
                    },
                    singleLine = true,
                    enabled = !state.isSubmitting,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Phone, imeAction = ImeAction.Next),
                )
                OutlinedTextField(
                    value = state.code,
                    onValueChange = onCodeChange,
                    modifier = Modifier
                        .fillMaxWidth()
                        .testTag(TAG_CODE)
                        .semantics { contentType = ContentType.SmsOtpCode },
                    label = { Text(stringResource(R.string.login_code_label)) },
                    isError = state.codeInvalid || state.codeRejected,
                    supportingText = {
                        Text(
                            stringResource(
                                if (state.codeInvalid) R.string.login_code_invalid else R.string.login_code_hint,
                            ),
                        )
                    },
                    singleLine = true,
                    enabled = !state.isSubmitting,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.NumberPassword, imeAction = ImeAction.Done),
                    keyboardActions = KeyboardActions(onDone = { onSubmit() }),
                )
                state.error?.let { error ->
                    Text(
                        text = stringResource(error.messageRes()),
                        color = MaterialTheme.colorScheme.error,
                        style = MaterialTheme.typography.bodyMedium,
                        modifier = Modifier.testTag(TAG_ERROR),
                    )
                }
                Button(
                    onClick = onSubmit,
                    enabled = !state.isSubmitting,
                    modifier = Modifier
                        .fillMaxWidth()
                        .testTag(TAG_SUBMIT),
                ) {
                    if (state.isSubmitting) {
                        ButtonProgress()
                    } else {
                        Text(stringResource(R.string.login_submit))
                    }
                }
            }
        }
    }
}

private fun LoginError.messageRes(): Int = when (this) {
    LoginError.InvalidCredentials -> R.string.login_error_invalid
    LoginError.NoActiveMembership -> R.string.login_error_no_membership
    LoginError.Suspended -> R.string.login_error_suspended
    LoginError.TooManyAttempts -> R.string.login_error_too_many
    LoginError.Network -> R.string.login_error_network
    LoginError.UpdateRequired -> R.string.login_error_update
    LoginError.Server -> R.string.login_error_server
}

internal const val TAG_PHONE = "login_phone"
internal const val TAG_CODE = "login_code"
internal const val TAG_SUBMIT = "login_submit"
internal const val TAG_ERROR = "login_error"

@Preview(showBackground = true)
@Composable
private fun LoginScreenPreview() {
    NailsTheme {
        LoginScreen(
            state = LoginUiState(phoneDigits = "67123", error = LoginError.InvalidCredentials),
            onPhoneChange = {},
            onCodeChange = {},
            onSubmit = {},
        )
    }
}
