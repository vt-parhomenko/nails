package ua.nails.core.database

import androidx.room3.Dao
import androidx.room3.Insert
import androidx.room3.OnConflictStrategy
import androidx.room3.Query
import androidx.room3.Transaction
import kotlinx.coroutines.flow.Flow

@Dao
abstract class CalendarCacheDao {
    /** Cached days of [from]..[to] (`YYYY-MM-DD`, inclusive); emits again after every change. */
    @Transaction
    @Query("SELECT * FROM calendar_days WHERE date BETWEEN :from AND :to ORDER BY date")
    abstract fun observeDays(from: String, to: String): Flow<List<CachedCalendarDay>>

    /**
     * Replaces the whole range [from]..[to] with [days] in one transaction: days, masters or appointments that
     * the server no longer returns disappear (architecture 10.7, "зміни та видалення"). Then drops days outside
     * [keepFrom]..[keepTo]: only the latest answers around today are kept.
     */
    @Transaction
    open suspend fun replaceRange(from: String, to: String, days: List<CalendarDayRows>, keepFrom: String, keepTo: String) {
        deleteRange(from, to)
        insertDays(days.map { it.day })
        insertStaffDays(days.flatMap { it.staff })
        insertIntervals(days.flatMap { it.intervals })
        upsertAppointments(days.flatMap { it.appointments })
        deleteOutside(keepFrom, keepTo)
    }

    /** One cached appointment block by id: the details screen shows it while offline. */
    @Query("SELECT * FROM calendar_appointments WHERE id = :id LIMIT 1")
    abstract fun observeAppointment(id: String): Flow<CalendarAppointmentEntity?>

    /** Everything goes: sign-out, another account (architecture 10.9). */
    @Query("DELETE FROM calendar_days")
    abstract suspend fun clear()

    @Query("DELETE FROM calendar_days WHERE date BETWEEN :from AND :to")
    protected abstract suspend fun deleteRange(from: String, to: String)

    @Query("DELETE FROM calendar_days WHERE date < :from OR date > :to")
    protected abstract suspend fun deleteOutside(from: String, to: String)

    @Insert
    protected abstract suspend fun insertDays(days: List<CalendarDayEntity>)

    @Insert
    protected abstract suspend fun insertStaffDays(staff: List<StaffDayEntity>)

    @Insert
    protected abstract suspend fun insertIntervals(intervals: List<IntervalEntity>)

    /** REPLACE: an appointment moved from a day outside the refreshed range leaves that day. */
    @Insert(onConflict = OnConflictStrategy.REPLACE)
    protected abstract suspend fun upsertAppointments(appointments: List<CalendarAppointmentEntity>)
}
