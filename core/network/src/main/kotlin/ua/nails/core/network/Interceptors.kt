package ua.nails.core.network

import okhttp3.Interceptor
import okhttp3.Response

internal const val HEADER_APP_VERSION = "X-App-Version"
internal const val HEADER_AUTHORIZATION = "Authorization"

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
