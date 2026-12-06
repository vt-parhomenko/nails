package ua.nails.core.database

import androidx.room3.ColumnTypeConverter
import androidx.room3.ColumnTypeConverters
import androidx.room3.Database
import androidx.room3.RoomDatabase
import kotlinx.serialization.builtins.ListSerializer
import kotlinx.serialization.builtins.serializer
import kotlinx.serialization.json.Json

/**
 * Local cache of the app (architecture 10.2, 10.7): the last answers of "Сьогодні" and "Тиждень", and the merges of
 * clients done on this device (for «Роз'єднати», architecture 10.15). It is a cache, so a schema change simply drops
 * it (`fallbackToDestructiveMigration`) and the screens reload. Schemas are exported to `core/database/schemas`.
 *
 * Version 2 (plan 1.4.3): `client_merges`.
 */
@Database(
    entities = [
        CalendarDayEntity::class,
        StaffDayEntity::class,
        IntervalEntity::class,
        CalendarAppointmentEntity::class,
        ClientMergeEntity::class,
    ],
    version = 2,
    exportSchema = true,
)
@ColumnTypeConverters(CacheConverters::class)
abstract class NailsCacheDatabase : RoomDatabase() {
    abstract fun calendarCacheDao(): CalendarCacheDao

    abstract fun clientMergeDao(): ClientMergeDao

    companion object {
        const val FILE_NAME = "nails-cache.db"
    }
}

internal class CacheConverters {
    @ColumnTypeConverter
    fun fromStrings(value: List<String>): String = json.encodeToString(strings, value)

    @ColumnTypeConverter
    fun toStrings(value: String): List<String> = json.decodeFromString(strings, value)

    private companion object {
        val json = Json
        val strings = ListSerializer(String.serializer())
    }
}
