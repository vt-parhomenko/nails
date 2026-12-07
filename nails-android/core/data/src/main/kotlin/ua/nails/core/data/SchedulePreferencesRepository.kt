package ua.nails.core.data

import javax.inject.Inject
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.map
import ua.nails.core.datastore.SchedulePreferencesStore
import ua.nails.core.model.DayView

/**
 * How the day screen shows a day on this device (plan 1.4.13): «Сітка» (the main view) or «Список». Device setting,
 * not account data: [AccountDataCleaner] keeps it, like the appearance.
 */
interface SchedulePreferencesRepository {
    /** A new user (nothing stored) gets the grid. */
    val dayView: Flow<DayView>

    suspend fun setDayView(view: DayView)
}

internal class DeviceSchedulePreferencesRepository @Inject constructor(
    private val store: SchedulePreferencesStore,
) : SchedulePreferencesRepository {
    override val dayView: Flow<DayView> = store.preferences.map { DayView.fromKey(it.dayView) }.distinctUntilChanged()

    override suspend fun setDayView(view: DayView) = store.update { it.copy(dayView = view.key) }
}
