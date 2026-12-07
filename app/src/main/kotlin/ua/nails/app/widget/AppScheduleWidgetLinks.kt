package ua.nails.app.widget

import android.content.Context
import android.content.Intent
import dagger.Binds
import dagger.Module
import dagger.hilt.InstallIn
import dagger.hilt.components.SingletonComponent
import java.time.LocalDate
import java.time.LocalTime
import javax.inject.Inject
import ua.nails.app.MainActivity
import ua.nails.app.navigation.AppLink
import ua.nails.feature.widget.ScheduleWidgetLinks

/**
 * Taps of the home screen widget (plan 1.4.11) open `MainActivity` with [AppLink] extras, as push does: an
 * appointment, a day, or a new appointment at a free seat of the strip (plan 1.4.13) over the root of «Сьогодні».
 * `singleTop` brings an open app to the screen instead of a copy.
 */
internal class AppScheduleWidgetLinks @Inject constructor() : ScheduleWidgetLinks {
    override fun app(context: Context): Intent = activity(context)

    override fun appointment(context: Context, id: String): Intent =
        activity(context).putExtra(AppLink.EXTRA_OPEN, AppLink.OPEN_APPOINTMENT).putExtra(AppLink.EXTRA_ID, id)

    override fun day(context: Context, date: LocalDate): Intent =
        activity(context).putExtra(AppLink.EXTRA_OPEN, AppLink.OPEN_DAY).putExtra(AppLink.EXTRA_DATE, date.toString())

    override fun week(context: Context, date: LocalDate): Intent =
        activity(context).putExtra(AppLink.EXTRA_OPEN, AppLink.OPEN_WEEK).putExtra(AppLink.EXTRA_DATE, date.toString())

    override fun book(context: Context, date: LocalDate, time: LocalTime, staffId: String): Intent =
        activity(context)
            .putExtra(AppLink.EXTRA_OPEN, AppLink.OPEN_BOOK)
            .putExtra(AppLink.EXTRA_DATE, date.toString())
            .putExtra(AppLink.EXTRA_TIME, time.toString())
            .putExtra(AppLink.EXTRA_STAFF, staffId)

    private fun activity(context: Context) =
        Intent(context, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
}

@Module
@InstallIn(SingletonComponent::class)
internal interface WidgetModule {
    @Binds
    fun scheduleWidgetLinks(impl: AppScheduleWidgetLinks): ScheduleWidgetLinks
}
