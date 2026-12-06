package ua.nails.feature.rules

import ua.nails.core.model.BookingRules
import ua.nails.core.model.ConfirmationMode
import ua.nails.core.model.DayMinute
import ua.nails.core.model.RuleOverrides

/** A booking rule as the API names it (architecture 7.18), with the allowed range of a number. */
enum class RuleField(val apiKey: String, val range: IntRange? = null) {
    Confirmation("confirmation_mode"),
    Step("slot_step_minutes", BookingRules.SLOT_STEP_MIN..BookingRules.SLOT_STEP_MAX),
    Compaction("compaction_enabled"),
    CompactionSlots("compaction_slots", 1..BookingRules.COMPACTION_SLOTS_MAX),
    MinLead("min_lead_minutes", 0..BookingRules.MIN_LEAD_MAX),
    Horizon("horizon_days", 1..BookingRules.HORIZON_MAX),
    BufferBefore("default_buffer_before_min", 0..BookingRules.BUFFER_MAX),
    BufferAfter("default_buffer_after_min", 0..BookingRules.BUFFER_MAX),
    AnyStaff("allow_any_staff"),
    Reminders("reminders_enabled"),
    ReminderTime("reminder_time"),
    DateFrom("date_from"),
    DateTo("date_to"),

    /** A period without a single rule (422 `errors.rules`). */
    Rules("rules"),
    ;

    /** The number typed for this field, if it is one in the range. */
    fun parse(text: String?): Int? = text?.trim()?.toIntOrNull()?.takeIf { range == null || it in range }

    companion object {
        fun fromApi(key: String): RuleField? = entries.firstOrNull { it.apiKey == key }
    }
}

/** First server message of each known field of 422 `errors`; unknown keys are returned apart. */
internal fun ruleErrors(fieldErrors: Map<String, List<String>>): Pair<Map<RuleField, String>, List<String>> {
    val known = mutableMapOf<RuleField, String>()
    val other = mutableListOf<String>()
    fieldErrors.forEach { (key, messages) ->
        val message = messages.firstOrNull() ?: return@forEach
        val field = RuleField.fromApi(key)
        if (field != null) known[field] = message else other += message
    }
    return known to other
}

/** The general rules as the master edits them: numbers as typed. */
data class RulesForm(
    val confirmation: ConfirmationMode,
    val stepBackToBack: Boolean,
    val step: String,
    val compaction: Boolean,
    val compactionSlots: String,
    val minLead: String,
    val horizon: String,
    val bufferBefore: String,
    val bufferAfter: String,
    val allowAnyStaff: Boolean,
    val reminders: Boolean,
    val reminderTime: DayMinute,
) {
    /** Fields whose number is out of range or empty. */
    val invalid: Set<RuleField>
        get() = buildSet {
            if (!stepBackToBack && RuleField.Step.parse(step) == null) add(RuleField.Step)
            if (RuleField.CompactionSlots.parse(compactionSlots) == null) add(RuleField.CompactionSlots)
            if (RuleField.MinLead.parse(minLead) == null) add(RuleField.MinLead)
            if (RuleField.Horizon.parse(horizon) == null) add(RuleField.Horizon)
            if (RuleField.BufferBefore.parse(bufferBefore) == null) add(RuleField.BufferBefore)
            if (RuleField.BufferAfter.parse(bufferAfter) == null) add(RuleField.BufferAfter)
        }

    /** The rules to send, or null while a number is wrong. */
    fun toRules(version: Long): BookingRules? {
        if (invalid.isNotEmpty()) return null
        return BookingRules(
            minLeadMinutes = RuleField.MinLead.parse(minLead)!!,
            horizonDays = RuleField.Horizon.parse(horizon)!!,
            slotStepMinutes = if (stepBackToBack) null else RuleField.Step.parse(step),
            bufferBeforeMin = RuleField.BufferBefore.parse(bufferBefore)!!,
            bufferAfterMin = RuleField.BufferAfter.parse(bufferAfter)!!,
            compactionEnabled = compaction,
            compactionSlots = RuleField.CompactionSlots.parse(compactionSlots)!!,
            confirmationMode = confirmation,
            allowAnyStaff = allowAnyStaff,
            remindersEnabled = reminders,
            reminderTime = reminderTime,
            version = version,
        )
    }

    companion object {
        /** A step the form offers when the master leaves «впритул». */
        const val DEFAULT_STEP = 30

        fun of(rules: BookingRules) = RulesForm(
            confirmation = rules.confirmationMode,
            stepBackToBack = rules.slotStepMinutes == null,
            step = (rules.slotStepMinutes ?: DEFAULT_STEP).toString(),
            compaction = rules.compactionEnabled,
            compactionSlots = rules.compactionSlots.toString(),
            minLead = rules.minLeadMinutes.toString(),
            horizon = rules.horizonDays.toString(),
            bufferBefore = rules.bufferBeforeMin.toString(),
            bufferAfter = rules.bufferAfterMin.toString(),
            allowAnyStaff = rules.allowAnyStaff,
            reminders = rules.remindersEnabled,
            reminderTime = rules.reminderTime,
        )
    }
}

/**
 * What a period overrides, as the master edits it: a null field — «як у загальних правилах»; numbers as typed.
 * Compaction is one choice (on/off with N).
 */
data class OverridesForm(
    val confirmation: ConfirmationMode? = null,
    val step: String? = null,
    val compaction: Boolean? = null,
    val compactionSlots: String? = null,
    val minLead: String? = null,
    val horizon: String? = null,
    val bufferBefore: String? = null,
    val bufferAfter: String? = null,
    val allowAnyStaff: Boolean? = null,
) {
    val invalid: Set<RuleField>
        get() = buildSet {
            if (step != null && RuleField.Step.parse(step) == null) add(RuleField.Step)
            if (compaction == true && RuleField.CompactionSlots.parse(compactionSlots) == null) add(RuleField.CompactionSlots)
            if (minLead != null && RuleField.MinLead.parse(minLead) == null) add(RuleField.MinLead)
            if (horizon != null && RuleField.Horizon.parse(horizon) == null) add(RuleField.Horizon)
            if (bufferBefore != null && RuleField.BufferBefore.parse(bufferBefore) == null) add(RuleField.BufferBefore)
            if (bufferAfter != null && RuleField.BufferAfter.parse(bufferAfter) == null) add(RuleField.BufferAfter)
        }

    /** Null while a number is wrong. */
    fun toOverrides(): RuleOverrides? {
        if (invalid.isNotEmpty()) return null
        return RuleOverrides(
            minLeadMinutes = minLead?.let(RuleField.MinLead::parse),
            horizonDays = horizon?.let(RuleField.Horizon::parse),
            slotStepMinutes = step?.let(RuleField.Step::parse),
            bufferBeforeMin = bufferBefore?.let(RuleField.BufferBefore::parse),
            bufferAfterMin = bufferAfter?.let(RuleField.BufferAfter::parse),
            compactionEnabled = compaction,
            compactionSlots = if (compaction == true) RuleField.CompactionSlots.parse(compactionSlots) else null,
            confirmationMode = confirmation,
            allowAnyStaff = allowAnyStaff,
        )
    }

    companion object {
        fun of(rules: RuleOverrides) = OverridesForm(
            confirmation = rules.confirmationMode,
            step = rules.slotStepMinutes?.toString(),
            compaction = rules.compactionEnabled ?: rules.compactionSlots?.let { true },
            compactionSlots = rules.compactionSlots?.toString(),
            minLead = rules.minLeadMinutes?.toString(),
            horizon = rules.horizonDays?.toString(),
            bufferBefore = rules.bufferBeforeMin?.toString(),
            bufferAfter = rules.bufferAfterMin?.toString(),
            allowAnyStaff = rules.allowAnyStaff,
        )
    }
}
