package ua.nails.core.network

import java.io.IOException
import kotlin.coroutines.cancellation.CancellationException
import kotlinx.serialization.SerializationException
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.intOrNull
import okhttp3.Headers
import okhttp3.ResponseBody
import retrofit2.HttpException

internal object ErrorMapping {
    /** RFC 9457 members and our `code`/`errors`; everything else is an extension of the problem. */
    private val STANDARD_MEMBERS = setOf("type", "title", "status", "detail", "instance", "code", "errors")

    fun fromThrowable(json: Json, t: Throwable): ApiError = when (t) {
        is CancellationException -> throw t
        is ApiError -> t
        is HttpException -> {
            val response = t.response()
            fromHttp(json, t.code(), response?.headers() ?: Headers.headersOf(), response?.errorBody())
        }
        is SerializationException, is IllegalArgumentException, is java.time.DateTimeException ->
            ApiError.Unexpected(t)
        is IOException -> ApiError.Network(t)
        else -> ApiError.Unexpected(t)
    }

    fun fromHttp(json: Json, status: Int, headers: Headers, body: ResponseBody?): ApiError {
        val problem = body?.use { parseProblem(json, it.string()) }
        return when {
            status == 401 -> ApiError.Unauthorized(problem)
            status == 426 || problem?.code == ProblemCode.APP_UPDATE_REQUIRED -> ApiError.UpdateRequired(problem)
            status == 429 -> ApiError.RateLimited(headers["Retry-After"]?.trim()?.toLongOrNull(), problem)
            else -> ApiError.Http(status, problem)
        }
    }

    /** Lenient: a Cloudflare HTML page or an empty body simply gives null. */
    fun parseProblem(json: Json, raw: String): Problem? {
        if (raw.isBlank()) return null
        val obj = try {
            json.parseToJsonElement(raw) as? JsonObject
        } catch (_: SerializationException) {
            null
        } ?: return null
        fun str(key: String) = (obj[key] as? JsonPrimitive)?.takeIf { it.isString }?.contentOrNull
        val fieldErrors = (obj["errors"] as? JsonObject)?.mapValues { (_, value) ->
            when (value) {
                is JsonArray -> value.mapNotNull { (it as? JsonPrimitive)?.contentOrNull }
                is JsonPrimitive -> listOfNotNull(value.contentOrNull)
                else -> emptyList()
            }
        }.orEmpty()
        val problem = Problem(
            status = (obj["status"] as? JsonPrimitive)?.intOrNull,
            code = str("code"),
            title = str("title"),
            detail = str("detail"),
            fieldErrors = fieldErrors,
            extensions = JsonObject(obj.filterKeys { it !in STANDARD_MEMBERS }),
        )
        return problem.takeIf { it.status != null || it.code != null || it.title != null || it.fieldErrors.isNotEmpty() }
    }
}

/** Runs one API call and classifies any failure. */
internal suspend inline fun <T> apiCall(json: Json, crossinline block: suspend () -> T): ApiResult<T> =
    try {
        ApiResult.Success(block())
    } catch (t: Throwable) {
        ApiResult.Failure(ErrorMapping.fromThrowable(json, t))
    }
