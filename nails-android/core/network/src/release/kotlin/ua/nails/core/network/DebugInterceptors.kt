package ua.nails.core.network

import okhttp3.Interceptor

/** Release build: no HTTP logging. */
internal fun debugInterceptors(): List<Interceptor> = emptyList()
