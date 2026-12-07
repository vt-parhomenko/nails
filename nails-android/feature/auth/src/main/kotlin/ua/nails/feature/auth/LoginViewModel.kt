package ua.nails.feature.auth

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import javax.inject.Inject
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import ua.nails.core.data.SessionRepository
import ua.nails.core.model.UaPhone
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode

data class LoginUiState(
    /** Up to 9 national digits typed after the fixed "+380" prefix. */
    val phoneDigits: String = "",
    val code: String = "",
    val isSubmitting: Boolean = false,
    val phoneInvalid: Boolean = false,
    /** The typed code is not 6 digits (checked before calling the server). */
    val codeInvalid: Boolean = false,
    /**
     * The server rejected a well-formed code (422 `login_code_invalid` names the `code` field): the field is
     * marked, but its text must not say "6 digits" — the form error tells what is wrong.
     */
    val codeRejected: Boolean = false,
    val error: LoginError? = null,
)

/** Form-level errors; texts live in string resources (`login_error_*`). */
enum class LoginError {
    InvalidCredentials,

    /** The code is right, but the user has no active membership in any tenant (403 `no_active_membership`). */
    NoActiveMembership,

    /** The operator suspended the tenant (403 `tenant_suspended`, architecture 7.21). */
    Suspended,
    TooManyAttempts,
    Network,
    UpdateRequired,
    Server,
}

@HiltViewModel
class LoginViewModel @Inject constructor(
    private val sessions: SessionRepository,
) : ViewModel() {

    private val _state = MutableStateFlow(LoginUiState())
    val state: StateFlow<LoginUiState> = _state.asStateFlow()

    fun onPhoneChange(input: String) {
        _state.update {
            it.copy(phoneDigits = UaPhone.nationalDigits(input), phoneInvalid = false, codeRejected = false, error = null)
        }
    }

    fun onCodeChange(input: String) {
        _state.update {
            it.copy(code = input.filter(Char::isDigit).take(CODE_LENGTH), codeInvalid = false, codeRejected = false, error = null)
        }
    }

    fun submit() {
        val current = _state.value
        if (current.isSubmitting) return
        val phone = UaPhone.normalize(current.phoneDigits)
        val codeValid = current.code.length == CODE_LENGTH
        if (phone == null || !codeValid) {
            _state.update { it.copy(phoneInvalid = phone == null, codeInvalid = !codeValid) }
            return
        }
        _state.update { it.copy(isSubmitting = true, error = null) }
        viewModelScope.launch {
            when (val result = sessions.login(phone, current.code)) {
                // Navigation follows the session flow; nothing else to do here.
                is ApiResult.Success -> _state.update { it.copy(isSubmitting = false) }
                is ApiResult.Failure -> _state.update { it.withError(result.error) }
            }
        }
    }

    private fun LoginUiState.withError(error: ApiError): LoginUiState {
        val fields = (error as? ApiError.Http)?.problem?.fieldErrors.orEmpty()
        return copy(
            isSubmitting = false,
            phoneInvalid = "phone" in fields,
            codeRejected = "code" in fields,
            error = when (error) {
                is ApiError.Unauthorized -> LoginError.InvalidCredentials
                is ApiError.Http -> when {
                    error.problem?.code == ProblemCode.NO_ACTIVE_MEMBERSHIP -> LoginError.NoActiveMembership
                    error.problem?.code == ProblemCode.TENANT_SUSPENDED -> LoginError.Suspended
                    error.status in INVALID_CREDENTIALS_STATUSES -> LoginError.InvalidCredentials
                    else -> LoginError.Server
                }
                is ApiError.RateLimited -> LoginError.TooManyAttempts
                is ApiError.Network -> LoginError.Network
                is ApiError.UpdateRequired -> LoginError.UpdateRequired
                is ApiError.Unexpected -> LoginError.Server
            },
        )
    }

    companion object {
        /** One-time code length (architecture 7.3), the same for SMS and `auth:login-code`. */
        const val CODE_LENGTH = 6

        /**
         * Statuses that mean "wrong phone or code" (server 1.1.8: 422 `login_code_invalid` / `validation_failed`);
         * anything else (403 without a known code, 404, 5xx…) is a server problem.
         */
        private val INVALID_CREDENTIALS_STATUSES = setOf(400, 422)
    }
}
