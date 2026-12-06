package ua.nails.core.model

import java.time.DayOfWeek
import java.time.LocalDate
import java.time.LocalTime
import java.time.OffsetDateTime

/** Working time or a break (architecture 4.4). */
enum class IntervalKind(val apiValue: String) {
    Work("work"),
    Break("break"),
    ;

    companion object {
        fun fromApi(value: String?): IntervalKind = if (value == Break.apiValue) Break else Work
    }
}

/**
 * A time of day in the tenant time zone as the schedule API writes it (`HH:MM`, architecture 7.17): minutes from
 * midnight, 0..1440 — the end of an interval may be `24:00`, which [LocalTime] cannot hold.
 */
@JvmInline
value class DayMinute(val minutes: Int) : Comparable<DayMinute> {
    init {
        require(minutes in 0..MINUTES_IN_DAY) { "Out of the day: $minutes" }
    }

    val hour: Int get() = minutes / MINUTES_IN_HOUR
    val minute: Int get() = minutes % MINUTES_IN_HOUR

    override fun compareTo(other: DayMinute): Int = minutes.compareTo(other.minutes)

    /** `09:00`, `24:00`. */
    override fun toString(): String = "%02d:%02d".format(hour, minute)

    companion object {
        const val MINUTES_IN_HOUR = 60
        const val MINUTES_IN_DAY = 24 * MINUTES_IN_HOUR
        val MIDNIGHT = DayMinute(0)
        val END_OF_DAY = DayMinute(MINUTES_IN_DAY)

        fun of(hour: Int, minute: Int = 0) = DayMinute(hour * MINUTES_IN_HOUR + minute)

        fun of(time: LocalTime) = of(time.hour, time.minute)

        /** `HH:MM` (also `24:00`); null for anything else. */
        fun parse(value: String): DayMinute? {
            val match = PATTERN.matchEntire(value.trim()) ?: return null
            val (h, m) = match.destructured
            val minutes = h.toInt() * MINUTES_IN_HOUR + m.toInt()
            return if (m.toInt() < MINUTES_IN_HOUR && minutes <= MINUTES_IN_DAY) DayMinute(minutes) else null
        }

        private val PATTERN = Regex("""(\d{1,2}):(\d{2})""")
    }
}

/**
 * A row of a weekly template or of a schedule exception (architecture 4.4, 7.17). [weekday] null — every day of the
 * exception's period (a template always names the day).
 */
data class ScheduleInterval(
    val weekday: DayOfWeek?,
    val start: DayMinute,
    val end: DayMinute,
    val kind: IntervalKind = IntervalKind.Work,
)

/**
 * A version of the master's weekly template (GET /staff/{id}/schedule/templates): in force from [validFrom] to
 * [validTo] (null — open-ended). A day of the week without rows is a day off.
 */
data class WeeklyTemplate(
    val id: String,
    val validFrom: LocalDate,
    val validTo: LocalDate?,
    val intervals: List<ScheduleInterval>,
) {
    fun intervalsOf(day: DayOfWeek): List<ScheduleInterval> =
        intervals.filter { it.weekday == day }.sortedWith(compareBy({ it.kind != IntervalKind.Work }, { it.start }))

    fun isInForceOn(date: LocalDate): Boolean = !date.isBefore(validFrom) && (validTo == null || !date.isAfter(validTo))
}

/** What a schedule exception does on its dates (architecture 4.4). */
enum class ExceptionMode(val apiValue: String) {
    /** A day off. */
    DayOff("day_off"),

    /** Its own working time and breaks instead of the template; a weekday without rows is a day off. */
    Replace("replace"),

    /** Extra working time on top of the template. */
    AddWork("add_work"),

    /** A one-off break or busy time («зайнятість 14–15»). */
    AddBreak("add_break"),
    ;

    /** The only interval kind allowed, if the mode allows one kind only. */
    val onlyKind: IntervalKind?
        get() = when (this) {
            AddWork -> IntervalKind.Work
            AddBreak -> IntervalKind.Break
            DayOff, Replace -> null
        }

    val allowsIntervals: Boolean get() = this != DayOff

    companion object {
        /** Unknown modes are shown as «інший графік»: the app does not edit what it does not understand. */
        fun fromApi(value: String?): ExceptionMode = entries.firstOrNull { it.apiValue == value } ?: Replace
    }
}

/**
 * A schedule exception on a date or a period (architecture 4.4, 7.17). Several may cover one date: the later one
 * ([createdAt]) wins.
 */
data class ScheduleException(
    val id: String,
    val staffId: String,
    val dateFrom: LocalDate,
    val dateTo: LocalDate,
    val mode: ExceptionMode,
    val note: String?,
    val intervals: List<ScheduleInterval>,
    /** `manual` (from the app) or `agent` (a confirmed plan of the voice agent). */
    val source: String? = null,
    val createdAt: OffsetDateTime? = null,
    val version: Long = 0,
)

/**
 * An exception as the editor sends it: POST creates it, PATCH (architecture 7.17) replaces every field of an existing
 * one — the server checks only dates that changed, so an exception already in progress stays editable. [dateTo]
 * equal to [dateFrom] — one day; null [note] — none.
 */
data class ScheduleExceptionDraft(
    val dateFrom: LocalDate,
    val dateTo: LocalDate,
    val mode: ExceptionMode,
    val note: String?,
    val intervals: List<ScheduleInterval>,
)

/** Who confirms a new booking of a client (architecture 4.4). */
enum class ConfirmationMode(val apiValue: String) {
    Auto("auto"),
    Manual("manual"),
    ;

    companion object {
        fun fromApi(value: String?): ConfirmationMode = if (value == Manual.apiValue) Manual else Auto
    }
}

/**
 * The general booking rules of the tenant (GET/PUT /booking-rules, architecture 4.4, 7.18): they hold on every date a
 * period does not override. Shared by the studio; only the owner changes them.
 */
data class BookingRules(
    /** Minimum time before a booking for clients, minutes (the master is not limited). */
    val minLeadMinutes: Int,
    /** How many days ahead clients see windows. */
    val horizonDays: Int,
    /** Grid step in minutes; null — windows back to back (step = duration + breaks). */
    val slotStepMinutes: Int?,
    /** Breaks for services without their own, minutes. */
    val bufferBeforeMin: Int,
    val bufferAfterMin: Int,
    /** Clients see only [compactionSlots] windows next to existing appointments (specification). */
    val compactionEnabled: Boolean,
    val compactionSlots: Int,
    val confirmationMode: ConfirmationMode,
    /** «Будь-який вільний майстер» on the booking page (studio). */
    val allowAnyStaff: Boolean,
    /** Reminders to clients the day before (sent from stage 2). */
    val remindersEnabled: Boolean,
    val reminderTime: DayMinute,
    val version: Long = 0,
) {
    companion object {
        /** Server limits (architecture 7.18). */
        const val MIN_LEAD_MAX = 43_200
        const val HORIZON_MAX = 365
        const val SLOT_STEP_MIN = 5
        const val SLOT_STEP_MAX = 480
        const val BUFFER_MAX = 240
        const val COMPACTION_SLOTS_MAX = 20
    }
}

/**
 * The rules a period overrides (architecture 7.18); a null field — «як у загальних правилах». Reminders are never
 * overridden. [slotStepMinutes] cannot return to «впритул» if the general rules have a step.
 */
data class RuleOverrides(
    val minLeadMinutes: Int? = null,
    val horizonDays: Int? = null,
    val slotStepMinutes: Int? = null,
    val bufferBeforeMin: Int? = null,
    val bufferAfterMin: Int? = null,
    val compactionEnabled: Boolean? = null,
    val compactionSlots: Int? = null,
    val confirmationMode: ConfirmationMode? = null,
    val allowAnyStaff: Boolean? = null,
) {
    val isEmpty: Boolean get() = this == RuleOverrides()
}

/** A period with other booking rules (GET /booking-rules/periods); [dateTo] null — open-ended. */
data class BookingRulesPeriod(
    val id: String,
    val dateFrom: LocalDate,
    val dateTo: LocalDate?,
    val rules: RuleOverrides,
    val version: Long = 0,
)
