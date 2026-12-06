package ua.nails.core.network

import okhttp3.Interceptor
import okhttp3.logging.HttpLoggingInterceptor

/** Debug build: log request lines and headers, never bodies (they contain phones and codes). */
internal fun debugInterceptors(): List<Interceptor> = listOf(
    HttpLoggingInterceptor().apply {
        level = HttpLoggingInterceptor.Level.HEADERS
        redactHeader(HEADER_AUTHORIZATION)
    },
)
