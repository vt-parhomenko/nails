package ua.nails.app

import android.app.Application
import dagger.hilt.android.HiltAndroidApp
import javax.inject.Inject
import ua.nails.core.data.refresh.DataLayerStartup

@HiltAndroidApp
class NailsApplication : Application() {
    /** Foreground and connectivity → refresh of the open screen (architecture 10.7). */
    @Inject
    lateinit var dataLayer: DataLayerStartup

    override fun onCreate() {
        super.onCreate()
        dataLayer.start()
    }
}
