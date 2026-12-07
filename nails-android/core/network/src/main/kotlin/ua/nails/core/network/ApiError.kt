package ua.nails.core.network

import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.intOrNull
import ua.nails.core.model.SlotAlternative
import ua.nails.core.network.model.SlotAlternativeDto
import ua.nails.core.network.model.toModel

/**
 * Every failure of a master API call, already classified for the UI. Screens turn it into a message with
 * `ApiError.toUserError()` from `:core:ui`; codes that need their own handling (`slot_taken`, `version_mismatch`…)
 * are checked with [problemCode] against [ProblemCode].
 */
sealed class ApiError(message: String? = null, cause: Throwable? = null) : Exception(message, cause) {
    /** No connection, timeout, DNS, TLS: the request may not have reached the server. */
    class Network(cause: Throwable) : ApiError(cause.message, cause)

    /** 401: token missing, expired or revoked. The session is already cleared by [AuthInterceptor]. */
    class Unauthorized(val problem: Problem?) : ApiError(problem?.title)

    /** 426 / `app_update_required`: this build is older than the server minimum. */
    class UpdateRequired(val problem: Problem?) : ApiError(problem?.title)

    /** 429: too many attempts. */
    class RateLimited(val retryAfterSeconds: Long?, val problem: Problem?) : ApiError(problem?.title)

    /** Any other HTTP error. [problem] is null when the body was not `application/problem+json`. */
    class Http(val status: Int, val problem: Problem?) : ApiError("HTTP $status ${problem?.code.orEmpty()}")

    /** Response could not be understood (malformed JSON, unexpected shape). */
    class Unexpected(cause: Throwable) : ApiError(cause.message, cause)
}

/** Machine-readable `code` of the problem behind this error, if the server sent one. */
val ApiError.problemCode: String?
    get() = when (this) {
        is ApiError.Http -> problem?.code
        is ApiError.Unauthorized -> problem?.code
        is ApiError.UpdateRequired -> problem?.code ?: ProblemCode.APP_UPDATE_REQUIRED
        is ApiError.RateLimited -> problem?.code ?: ProblemCode.TOO_MANY_REQUESTS
        is ApiError.Network, is ApiError.Unexpected -> null
    }

/** Problem details of an HTTP error, if the server sent them. */
val ApiError.problem: Problem?
    get() = when (this) {
        is ApiError.Http -> problem
        is ApiError.Unauthorized -> problem
        is ApiError.UpdateRequired -> problem
        is ApiError.RateLimited -> problem
        is ApiError.Network, is ApiError.Unexpected -> null
    }

/**
 * Free windows offered with 409 `slot_taken` (extension `alternatives`, up to three, architecture 7.13, 7.19).
 * Empty when the server found none nearby or the error is something else; unreadable items are skipped.
 */
val ApiError.slotAlternatives: List<SlotAlternative>
    get() {
        val items = problem?.takeIf { it.code == ProblemCode.SLOT_TAKEN }?.extensions?.get("alternatives") as? JsonArray
            ?: return emptyList()
        return items.mapNotNull { item ->
            runCatching { NetworkJson.decodeFromJsonElement(SlotAlternativeDto.serializer(), item).toModel() }.getOrNull()
        }
    }

/**
 * Names of the combos that hold a service the master tried to delete (409 `service_in_use`, extension `combos`,
 * architecture 7.16). Empty for any other error.
 */
val ApiError.serviceInUseCombos: List<String>
    get() {
        val items = problem?.takeIf { it.code == ProblemCode.SERVICE_IN_USE }?.extensions?.get("combos") as? JsonArray
            ?: return emptyList()
        return items.mapNotNull { ((it as? JsonObject)?.get("name") as? JsonPrimitive)?.contentOrNull?.takeIf(String::isNotBlank) }
    }

/**
 * RFC 9457 problem details with the machine-readable `code` (architecture 7.11).
 * [fieldErrors] are taken from the `errors` extension of 422 responses; every other non-standard member
 * (`alternatives`, `contacts`, `min_app_version`…) stays in [extensions] for the code that needs it.
 */
data class Problem(
    val status: Int?,
    val code: String?,
    val title: String?,
    val detail: String?,
    val fieldErrors: Map<String, List<String>> = emptyMap(),
    val extensions: JsonObject = JsonObject(emptyMap()),
) {
    /** Integer extension member, e.g. `min_app_version` of 426. */
    fun intExtension(name: String): Int? = (extensions[name] as? JsonPrimitive)?.intOrNull

    /** String extension member, e.g. `appointment_status` of 422 `invalid_status_transition`. */
    fun stringExtension(name: String): String? = (extensions[name] as? JsonPrimitive)?.takeIf { it.isString }?.contentOrNull
}

/**
 * Codes of the server catalog (architecture 7.11) that the app reacts to. The client tells errors apart only by
 * HTTP status and `code`, never by `title`.
 */
object ProblemCode {
    const val VALIDATION_FAILED = "validation_failed"
    const val UNAUTHENTICATED = "unauthenticated"
    const val FORBIDDEN = "forbidden"

    /** 403: the operator suspended the tenant (`tenant:suspend`, architecture 7.21); data and tokens stay. */
    const val TENANT_SUSPENDED = "tenant_suspended"
    const val NOT_FOUND = "not_found"
    const val TOO_MANY_REQUESTS = "too_many_requests"
    const val SERVER_ERROR = "server_error"
    const val SERVICE_UNAVAILABLE = "service_unavailable"
    const val LOGIN_CODE_INVALID = "login_code_invalid"
    const val NO_ACTIVE_MEMBERSHIP = "no_active_membership"
    const val SLOT_TAKEN = "slot_taken"
    const val CONTACT_MASTER = "contact_master"
    const val OUTSIDE_HOURS_CONFIRMATION_REQUIRED = "outside_hours_confirmation_required"

    /** 422: the appointment action is not allowed in its current status; `appointment_status` says which (7.19). */
    const val INVALID_STATUS_TRANSITION = "invalid_status_transition"

    /** 409: the appointment changed under the action (e.g. moved meanwhile); re-read it. */
    const val CONFLICT = "conflict"
    const val IDEMPOTENCY_KEY_REUSE = "idempotency_key_reuse"

    /** 409: the service is a part of a live combo and cannot be deleted; `combos` names them (7.16). */
    const val SERVICE_IN_USE = "service_in_use"

    /** 412: `If-Match` did not match. Re-read the resource and let the user decide again. */
    const val VERSION_MISMATCH = "version_mismatch"

    /** 428: PATCH without a usable `If-Match`. A bug of the client, never shown as the user's fault. */
    const val PRECONDITION_REQUIRED = "precondition_required"
    const val APP_UPDATE_REQUIRED = "app_update_required"

    /** 402 of POST /agent/turns: the AI credits of the period are used up; the manual interface works on (8.9). */
    const val CREDITS_EXHAUSTED = "credits_exhausted"

    /** 429 of POST /agent/turns: the daily AI limit of the tenant; it resets at 00:00 (8.9). */
    const val AI_DAILY_LIMIT = "ai_daily_limit"

    /**
     * 409 of an assistant plan's edit or confirmation: the plan changed since its card was shown (another device, the
     * time was just taken, the plan closed); extension `card` — the fresh card (8.15).
     */
    const val PLAN_STALE = "plan_stale"

    /** 409: the 15 minutes to confirm the plan are over; extension `card`. */
    const val PLAN_EXPIRED = "plan_expired"

    /** 409 of POST /agent/plans/{id}/undo: nothing undone; `detail`, `undo_reason`, `card` explain why (8.5.6). */
    const val UNDO_CONFLICT = "undo_conflict"
}

sealed interface ApiResult<out T> {
    data class Success<T>(val value: T) : ApiResult<T>
    data class Failure(val error: ApiError) : ApiResult<Nothing>
}

inline fun <T, R> ApiResult<T>.map(transform: (T) -> R): ApiResult<R> = when (this) {
    is ApiResult.Success -> ApiResult.Success(transform(value))
    is ApiResult.Failure -> this
}
