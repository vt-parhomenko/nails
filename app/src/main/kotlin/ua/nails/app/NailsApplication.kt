package ua.nails.app

import android.app.Application
import dagger.hilt.android.HiltAndroidApp
import javax.inject.Inject
import ua.nails.core.data.refresh.DataLayerStartup
import ua.nails.feature.widget.ScheduleWidgetSync

@HiltAndroidApp
class NailsApplication : Application() {
    /** Foreground and connectivity → refresh of the open screen (architecture 10.7). */
    @Inject
    lateinit var dataLayer: DataLayerStartup

    /** Keeps home screen widgets in step with the calendar cache, the sign-in and the color scheme (plan 1.4.11). */
    @Inject
    lateinit var scheduleWidget: ScheduleWidgetSync

    override fun onCreate() {
        super.onCreate()
        dataLayer.start()
        scheduleWidget.start()
    }
}
