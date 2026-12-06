package ua.nails.core.network

import okhttp3.Interceptor
import okhttp3.Response

internal const val HEADER_APP_VERSION = "X-App-Version"
internal const val HEADER_AUTHORIZATION = "Authorization"

/**
 * `If-Match: <version>` on every PATCH of the master API (architecture 7.1): `version` of the last response with
 * this resource. Without it the server answers 428 `precondition_required`, with a stale one 412 `version_mismatch`.
 */
const val HEADER_IF_MATCH = "If-Match"

/**
 * `Idempotency-Key: <uuid>` on creating appointments, replies and agent plan confirmations (architecture 7.8).
 * One new key per user action; a retry of the same action after a network failure reuses it. A replay carries
 * the response header `Idempotent-Replayed: true`.
 */
const val HEADER_IDEMPOTENCY_KEY = "Idempotency-Key"

/** Adds headers every request to the master API carries (architecture 7.1). */
internal class AppHeadersInterceptor(private val config: NetworkConfig) : Interceptor {
    override fun intercept(chain: Interceptor.Chain): Response = chain.proceed(
        chain.request().newBuilder()
            .header("Accept", "application/json")
            .header(HEADER_APP_VERSION, config.appVersionCode.toString())
            .build(),
    )
}

/** Adds the Bearer token and ends the session when the server answers 401 to it. */
internal class AuthInterceptor(private val tokens: AuthTokenProvider) : Interceptor {
    override fun intercept(chain: Interceptor.Chain): Response {
        val request = chain.request()
        val token = tokens.currentToken()
        if (token == null || request.header(HEADER_AUTHORIZATION) != null) return chain.proceed(request)
        val response = chain.proceed(
            request.newBuilder().header(HEADER_AUTHORIZATION, "Bearer $token").build(),
        )
        if (response.code == 401) tokens.onUnauthorized(token)
        return response
    }
}
