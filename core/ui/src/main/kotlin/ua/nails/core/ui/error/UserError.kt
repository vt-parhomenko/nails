package ua.nails.core.ui.error

import androidx.annotation.StringRes
import androidx.compose.runtime.Composable
import androidx.compose.ui.res.stringResource
import ua.nails.core.network.ApiError
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problemCode
import ua.nails.core.ui.R

/**
 * A failed call as the user should hear it, for any screen (architecture 7.11). Codes that need their own flow
 * (`slot_taken` with alternatives, `contact_master`, field errors of `validation_failed`) are handled by the
 * screen before falling back to this.
 */
enum class UserError(@param:StringRes val message: Int) {
    Network(R.string.error_network),
    UpdateRequired(R.string.error_update_required),
    TooManyRequests(R.string.error_too_many_requests),

    /** 412 `version_mismatch`: someone changed the data; the screen reloads it and the user decides again. */
    Stale(R.string.error_stale),
    Forbidden(R.string.error_forbidden),

    /** 403 `tenant_suspended`: the whole account is suspended by the operator, not this action (architecture 7.21). */
    Suspended(R.string.error_tenant_suspended),
    NotFound(R.string.error_not_found),

    /** 401: the session is already cleared and the app goes back to sign-in; shown only for a moment. */
    SignedOut(R.string.error_signed_out),
    Server(R.string.error_server),
}

fun ApiError.toUserError(): UserError = when (this) {
    is ApiError.Network -> UserError.Network
    is ApiError.UpdateRequired -> UserError.UpdateRequired
    is ApiError.RateLimited -> UserError.TooManyRequests
    is ApiError.Unauthorized -> UserError.SignedOut
    is ApiError.Unexpected -> UserError.Server
    is ApiError.Http -> when {
        problemCode == ProblemCode.VERSION_MISMATCH || status == 412 -> UserError.Stale
        problemCode == ProblemCode.TENANT_SUSPENDED -> UserError.Suspended
        status == 403 -> UserError.Forbidden
        status == 404 -> UserError.NotFound
        // 428 precondition_required is a bug of this build (PATCH without If-Match), never the user's fault.
        else -> UserError.Server
    }
}

@Composable
fun UserError.text(): String = stringResource(message)
