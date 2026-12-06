package ua.nails.app.di

import dagger.Module
import dagger.Provides
import dagger.hilt.components.SingletonComponent
import dagger.hilt.testing.TestInstallIn
import java.time.Clock
import java.time.Instant
import java.time.ZoneOffset
import javax.inject.Singleton
import ua.nails.core.data.AppInfo
import ua.nails.core.data.DeviceInfo
import ua.nails.core.network.NetworkConfig

/**
 * App tests: the real graph, but the API is a closed local port, so every call fails at once as "no connection"
 * instead of waiting for a timeout, and the clock is fixed. A test that needs a server sets [TestApi.baseUrl] (a
 * MockWebServer) before `hilt.inject()` and clears it after.
 */
@Module
@TestInstallIn(components = [SingletonComponent::class], replaces = [AppModule::class])
object TestAppModule {
    @Provides
    @Singleton
    fun networkConfig(): NetworkConfig = NetworkConfig(baseUrl = TestApi.baseUrl ?: CLOSED_PORT, appVersionCode = 1)

    private const val CLOSED_PORT = "http://127.0.0.1:9/"

    @Provides
    @Singleton
    fun deviceInfo(): DeviceInfo = DeviceInfo("Robolectric")

    @Provides
    fun appInfo(): AppInfo = AppInfo(versionName = "0.1.0-test", versionCode = 1)

    @Provides
    fun clock(): Clock = Clock.fixed(Instant.parse("2026-12-07T08:00:00Z"), ZoneOffset.UTC)
}

/** The API of the next Hilt component in a test; null — a closed port (offline). */
object TestApi {
    @Volatile
    var baseUrl: String? = null
}
