package ua.nails.core.network.di

import dagger.Binds
import dagger.Module
import dagger.Provides
import dagger.hilt.InstallIn
import dagger.hilt.components.SingletonComponent
import javax.inject.Singleton
import kotlinx.serialization.json.Json
import okhttp3.OkHttpClient
import ua.nails.core.network.AgentApi
import ua.nails.core.network.AgentNetworkDataSource
import ua.nails.core.network.AuthTokenProvider
import ua.nails.core.network.DefaultServerStatus
import ua.nails.core.network.MasterApi
import ua.nails.core.network.MasterNetworkDataSource
import ua.nails.core.network.NetworkConfig
import ua.nails.core.network.NetworkJson
import ua.nails.core.network.OkHttpRealtimeClient
import ua.nails.core.network.RealtimeClient
import ua.nails.core.network.RetrofitAgentNetworkDataSource
import ua.nails.core.network.RetrofitMasterNetworkDataSource
import ua.nails.core.network.ServerStatus
import ua.nails.core.network.createAgentApi
import ua.nails.core.network.createMasterApi
import ua.nails.core.network.createOkHttpClient
import ua.nails.core.network.realtimeHttpClient

@Module
@InstallIn(SingletonComponent::class)
internal object NetworkModule {
    @Provides
    @Singleton
    fun json(): Json = NetworkJson

    @Provides
    @Singleton
    fun okHttpClient(config: NetworkConfig, tokens: AuthTokenProvider, status: DefaultServerStatus, json: Json): OkHttpClient =
        createOkHttpClient(config, tokens, serverStatus = status, json = json)

    /** Mercure SSE (plan 1.4.7): the API client's pool and TLS, its own timeouts and no API interceptors. */
    @Provides
    @Singleton
    fun realtimeClient(client: OkHttpClient): RealtimeClient = OkHttpRealtimeClient(realtimeHttpClient(client))

    @Provides
    @Singleton
    fun masterApi(config: NetworkConfig, client: OkHttpClient, json: Json): MasterApi =
        createMasterApi(config, client, json)

    /** The master agent (plan 1.6.1). */
    @Provides
    @Singleton
    fun agentApi(config: NetworkConfig, client: OkHttpClient, json: Json): AgentApi =
        createAgentApi(config, client, json)
}

@Module
@InstallIn(SingletonComponent::class)
internal interface NetworkBindings {
    @Binds
    fun masterNetworkDataSource(impl: RetrofitMasterNetworkDataSource): MasterNetworkDataSource

    @Binds
    fun agentNetworkDataSource(impl: RetrofitAgentNetworkDataSource): AgentNetworkDataSource

    @Binds
    fun serverStatus(impl: DefaultServerStatus): ServerStatus
}
