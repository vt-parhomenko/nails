package ua.nails.core.network

import java.util.concurrent.TimeUnit
import kotlinx.serialization.json.Json
import okhttp3.Interceptor
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import retrofit2.Retrofit
import retrofit2.converter.kotlinx.serialization.asConverterFactory

/** JSON settings tolerant to additive API changes (new fields, new enum values). */
internal val NetworkJson: Json = Json {
    ignoreUnknownKeys = true
    explicitNulls = false
    isLenient = true
}

internal fun createOkHttpClient(
    config: NetworkConfig,
    tokens: AuthTokenProvider,
    extraInterceptors: List<Interceptor> = debugInterceptors(),
    serverStatus: DefaultServerStatus = DefaultServerStatus(),
    json: Json = NetworkJson,
): OkHttpClient = OkHttpClient.Builder()
    .connectTimeout(15, TimeUnit.SECONDS)
    .readTimeout(30, TimeUnit.SECONDS)
    .writeTimeout(30, TimeUnit.SECONDS)
    .callTimeout(60, TimeUnit.SECONDS)
    .addInterceptor(ServerStatusInterceptor(serverStatus, json))
    .addInterceptor(AppHeadersInterceptor(config))
    .addInterceptor(AuthInterceptor(tokens))
    .apply { extraInterceptors.forEach(::addInterceptor) }
    .build()

internal fun createMasterApi(config: NetworkConfig, client: OkHttpClient, json: Json = NetworkJson): MasterApi =
    createRetrofit(config, client, json).create(MasterApi::class.java)

/** The master agent (plan 1.6.1): the same client, headers and `data` envelope as [MasterApi]. */
internal fun createAgentApi(config: NetworkConfig, client: OkHttpClient, json: Json = NetworkJson): AgentApi =
    createRetrofit(config, client, json).create(AgentApi::class.java)

private fun createRetrofit(config: NetworkConfig, client: OkHttpClient, json: Json): Retrofit =
    Retrofit.Builder()
        .baseUrl(config.baseUrl)
        .client(client)
        .addConverterFactory(
            EnvelopeConverterFactory(json, json.asConverterFactory("application/json; charset=UTF-8".toMediaType())),
        )
        .build()
