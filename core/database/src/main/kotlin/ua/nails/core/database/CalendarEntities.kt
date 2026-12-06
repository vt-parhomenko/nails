package ua.nails.core.database

import androidx.room3.ColumnInfo
import androidx.room3.Embedded
import androidx.room3.Entity
import androidx.room3.ForeignKey
import androidx.room3.Index
import androidx.room3.PrimaryKey
import androidx.room3.Relation

// Last GET /calendar answers, day by day (architecture 10.7). Moments are kept as the server sent them
// (ISO 8601 with the tenant offset), dates as `YYYY-MM-DD`, so text order is date order.

/** A loaded day; deleting it deletes its masters, intervals and appointments (ON DELETE CASCADE). */
@Entity(tableName = "calendar_days")
data class CalendarDayEntity(
    @PrimaryKey val date: String,
    /** When the day came from the server, epoch milliseconds. */
    @ColumnInfo(name = "fetched_at") val fetchedAt: Long,
    @ColumnInfo(name = "calendar_version") val calendarVersion: Long,
)

/** A master of the day, in the order the server listed them; present even on a day off. */
@Entity(
    tableName = "calendar_staff_days",
    primaryKeys = ["date", "staff_id"],
    foreignKeys = [
        ForeignKey(
            entity = CalendarDayEntity::class,
            parentColumns = ["date"],
            childColumns = ["date"],
            onDelete = ForeignKey.CASCADE,
        ),
    ],
)
data class StaffDayEntity(
    val date: String,
    @ColumnInfo(name = "staff_id") val staffId: String,
    val position: Int,
)

@Entity(
    tableName = "calendar_intervals",
    foreignKeys = [
        ForeignKey(
            entity = StaffDayEntity::class,
            parentColumns = ["date", "staff_id"],
            childColumns = ["date", "staff_id"],
            onDelete = ForeignKey.CASCADE,
        ),
    ],
    indices = [Index("date", "staff_id")],
)
data class IntervalEntity(
    @PrimaryKey(autoGenerate = true) val id: Long = 0,
    val date: String,
    @ColumnInfo(name = "staff_id") val staffId: String,
    val kind: IntervalKind,
    @ColumnInfo(name = "starts_at") val startsAt: String,
    @ColumnInfo(name = "ends_at") val endsAt: String,
)

enum class IntervalKind { Work, Break }

/**
 * An appointment block. The id is the primary key: when a refresh of another day brings the same appointment
 * (it was moved), it leaves the old day.
 */
@Entity(
    tableName = "calendar_appointments",
    foreignKeys = [
        ForeignKey(
            entity = StaffDayEntity::class,
            parentColumns = ["date", "staff_id"],
            childColumns = ["date", "staff_id"],
            onDelete = ForeignKey.CASCADE,
        ),
    ],
    indices = [Index("date", "staff_id")],
)
data class CalendarAppointmentEntity(
    @PrimaryKey val id: String,
    val date: String,
    @ColumnInfo(name = "staff_id") val staffId: String,
    val status: String,
    @ColumnInfo(name = "starts_at") val startsAt: String,
    @ColumnInfo(name = "ends_at") val endsAt: String,
    @ColumnInfo(name = "buffer_before_min") val bufferBeforeMin: Int,
    @ColumnInfo(name = "buffer_after_min") val bufferAfterMin: Int,
    @ColumnInfo(name = "client_name") val clientName: String?,
    @ColumnInfo(name = "service_names") val serviceNames: List<String>,
)

/** A master's day with its intervals and appointments (order is not guaranteed: sort when mapping). */
data class StaffDayWithContent(
    @Embedded val staffDay: StaffDayEntity,
    @Relation(parentColumns = ["date", "staff_id"], entityColumns = ["date", "staff_id"])
    val intervals: List<IntervalEntity>,
    @Relation(parentColumns = ["date", "staff_id"], entityColumns = ["date", "staff_id"])
    val appointments: List<CalendarAppointmentEntity>,
)

/** A cached day as the screens read it. */
data class CachedCalendarDay(
    @Embedded val day: CalendarDayEntity,
    @Relation(entity = StaffDayEntity::class, parentColumns = ["date"], entityColumns = ["date"])
    val staff: List<StaffDayWithContent>,
)

/** Everything to write for one day of a refresh. */
data class CalendarDayRows(
    val day: CalendarDayEntity,
    val staff: List<StaffDayEntity>,
    val intervals: List<IntervalEntity>,
    val appointments: List<CalendarAppointmentEntity>,
)
