package ua.nails.core.network

/** Every failure of a master API call, already classified for the UI. */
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

/**
 * RFC 9457 problem details with the machine-readable `code` (architecture 7.11).
 * [fieldErrors] are taken from the `errors` extension of 422 responses.
 */
data class Problem(
    val status: Int?,
    val code: String?,
    val title: String?,
    val detail: String?,
    val fieldErrors: Map<String, List<String>> = emptyMap(),
)

sealed interface ApiResult<out T> {
    data class Success<T>(val value: T) : ApiResult<T>
    data class Failure(val error: ApiError) : ApiResult<Nothing>
}

inline fun <T, R> ApiResult<T>.map(transform: (T) -> R): ApiResult<R> = when (this) {
    is ApiResult.Success -> ApiResult.Success(transform(value))
    is ApiResult.Failure -> this
}
