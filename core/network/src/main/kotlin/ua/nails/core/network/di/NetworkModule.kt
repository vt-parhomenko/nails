package ua.nails.core.network.di

import dagger.Binds
import dagger.Module
import dagger.Provides
import dagger.hilt.InstallIn
import dagger.hilt.components.SingletonComponent
import javax.inject.Singleton
import kotlinx.serialization.json.Json
import okhttp3.OkHttpClient
import ua.nails.core.network.AuthTokenProvider
import ua.nails.core.network.DefaultServerStatus
import ua.nails.core.network.MasterApi
import ua.nails.core.network.MasterNetworkDataSource
import ua.nails.core.network.NetworkConfig
import ua.nails.core.network.NetworkJson
import ua.nails.core.network.RetrofitMasterNetworkDataSource
import ua.nails.core.network.ServerStatus
import ua.nails.core.network.createMasterApi
import ua.nails.core.network.createOkHttpClient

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

    @Provides
    @Singleton
    fun masterApi(config: NetworkConfig, client: OkHttpClient, json: Json): MasterApi =
        createMasterApi(config, client, json)
}

@Module
@InstallIn(SingletonComponent::class)
internal interface NetworkBindings {
    @Binds
    fun masterNetworkDataSource(impl: RetrofitMasterNetworkDataSource): MasterNetworkDataSource

    @Binds
    fun serverStatus(impl: DefaultServerStatus): ServerStatus
}
