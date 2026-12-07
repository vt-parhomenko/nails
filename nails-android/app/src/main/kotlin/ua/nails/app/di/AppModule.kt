package ua.nails.app.di

import android.os.Build
import dagger.Module
import dagger.Provides
import dagger.hilt.InstallIn
import dagger.hilt.components.SingletonComponent
import java.time.Clock
import javax.inject.Singleton
import ua.nails.app.BuildConfig
import ua.nails.core.data.AppInfo
import ua.nails.core.data.DeviceInfo
import ua.nails.core.network.NetworkConfig

@Module
@InstallIn(SingletonComponent::class)
object AppModule {
    @Provides
    @Singleton
    fun networkConfig(): NetworkConfig = NetworkConfig(
        baseUrl = BuildConfig.API_BASE_URL,
        appVersionCode = BuildConfig.VERSION_CODE,
    )

    @Provides
    @Singleton
    fun deviceInfo(): DeviceInfo {
        val model = Build.MODEL.orEmpty()
        val manufacturer = Build.MANUFACTURER.orEmpty()
        val name = if (model.startsWith(manufacturer, ignoreCase = true)) model else "$manufacturer $model"
        return DeviceInfo(name.trim().ifEmpty { "Android" })
    }

    @Provides
    fun appInfo(): AppInfo = AppInfo(versionName = BuildConfig.VERSION_NAME, versionCode = BuildConfig.VERSION_CODE)

    @Provides
    fun clock(): Clock = Clock.systemDefaultZone()
}
