package ua.nails.feature.rules

import androidx.annotation.StringRes
import androidx.compose.runtime.Composable
import androidx.compose.ui.res.stringResource
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.format.TextStyle
import ua.nails.core.model.ConfirmationMode
import ua.nails.core.model.ExceptionMode
import ua.nails.core.model.IntervalKind
import ua.nails.core.model.RuleOverrides
import ua.nails.core.model.ScheduleInterval
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.format.durationText

/** «Понеділок». */
internal fun DayOfWeek.fullName(): String = getDisplayName(TextStyle.FULL_STANDALONE, UkFormats.UK).replaceFirstChar { it.titlecase(UkFormats.UK) }

/** «Пн». */
internal fun DayOfWeek.shortName(): String = getDisplayName(TextStyle.SHORT_STANDALONE, UkFormats.UK).replaceFirstChar { it.titlecase(UkFormats.UK) }

/** «09:00–13:00, 15:00–19:00 · перерва 13:00–14:00», or «Вихідний» without working time. */
@Composable
internal fun intervalsText(intervals: List<ScheduleInterval>): String {
    val work = intervals.filter { it.kind == IntervalKind.Work }.sortedBy { it.start }
    val breaks = intervals.filter { it.kind == IntervalKind.Break }.sortedBy { it.start }
    if (work.isEmpty() && breaks.isEmpty()) return stringResource(R.string.schedule_day_off)
    val parts = mutableListOf<String>()
    if (work.isNotEmpty()) parts += work.joinToString(", ") { "${it.start}–${it.end}" }
    if (breaks.isNotEmpty()) parts += stringResource(R.string.schedule_break, breaks.joinToString(", ") { "${it.start}–${it.end}" })
    return parts.joinToString(" · ")
}

@StringRes
internal fun ExceptionMode.labelRes(): Int = when (this) {
    ExceptionMode.DayOff -> R.string.mode_day_off
    ExceptionMode.Replace -> R.string.mode_replace
    ExceptionMode.AddWork -> R.string.mode_add_work
    ExceptionMode.AddBreak -> R.string.mode_add_break
}

@StringRes
internal fun ExceptionMode.hintRes(): Int = when (this) {
    ExceptionMode.DayOff -> R.string.mode_day_off_hint
    ExceptionMode.Replace -> R.string.mode_replace_hint
    ExceptionMode.AddWork -> R.string.mode_add_work_hint
    ExceptionMode.AddBreak -> R.string.mode_add_break_hint
}

/** «8 грудня» or «8–12 грудня». */
internal fun datesText(from: LocalDate, to: LocalDate, today: LocalDate): String =
    if (from == to) UkFormats.dayMonth(from, today) else UkFormats.dateRange(from, to, today)

/** «Без обмежень», «2 год», «1 доба»-like text of a minimum lead time in minutes. */
@Composable
internal fun leadText(minutes: Int): String = if (minutes == 0) stringResource(R.string.rules_lead_none) else durationText(minutes)

/** What a period changes, in a line: «підтвердження вручну · крок 30 хв». */
@Composable
internal fun overridesText(rules: RuleOverrides, showAnyStaff: Boolean): String {
    val parts = mutableListOf<String>()
    rules.confirmationMode?.let {
        parts += stringResource(if (it == ConfirmationMode.Manual) R.string.summary_confirmation_manual else R.string.summary_confirmation_auto)
    }
    rules.slotStepMinutes?.let { parts += stringResource(R.string.summary_step, it) }
    rules.compactionEnabled?.let { enabled ->
        parts += if (enabled) {
            stringResource(R.string.summary_compaction_on, rules.compactionSlots ?: 0)
        } else {
            stringResource(R.string.summary_compaction_off)
        }
    }
    if (rules.compactionEnabled == null) rules.compactionSlots?.let { parts += stringResource(R.string.summary_compaction_on, it) }
    rules.minLeadMinutes?.let { parts += stringResource(R.string.summary_lead, leadText(it)) }
    rules.horizonDays?.let { parts += stringResource(R.string.summary_horizon, it) }
    if (rules.bufferBeforeMin != null || rules.bufferAfterMin != null) {
        parts += stringResource(R.string.summary_buffers, rules.bufferBeforeMin?.toString() ?: "–", rules.bufferAfterMin?.toString() ?: "–")
    }
    if (showAnyStaff) {
        rules.allowAnyStaff?.let { parts += stringResource(if (it) R.string.summary_any_staff_on else R.string.summary_any_staff_off) }
    }
    return parts.joinToString(" · ")
}
