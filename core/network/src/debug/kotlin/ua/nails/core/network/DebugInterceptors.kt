package ua.nails.core.network

import okhttp3.Interceptor
import okhttp3.logging.HttpLoggingInterceptor

/**
 * Query parameters with personal data or secrets, masked in the request and response lines of the log — the same set
 * the server's access log masks (`deploy/Caddyfile`): `q` is a client's name or phone, `cursor` carries the values of the
 * page edge (names too), `authorization` would be a token.
 */
internal val REDACTED_QUERY_PARAMS = listOf("q", "cursor", "authorization")

/**
 * Debug build: log request lines and headers, never bodies (they contain phones and codes). `Authorization` and the
 * [REDACTED_QUERY_PARAMS] are masked: the debug build runs on the customer's phone, and logcat is readable over adb.
 */
internal fun debugInterceptors(logger: HttpLoggingInterceptor.Logger = HttpLoggingInterceptor.Logger.DEFAULT): List<Interceptor> = listOf(
    HttpLoggingInterceptor(logger).apply {
        level = HttpLoggingInterceptor.Level.HEADERS
        redactHeader(HEADER_AUTHORIZATION)
        redactQueryParams(*REDACTED_QUERY_PARAMS.toTypedArray())
    },
)
