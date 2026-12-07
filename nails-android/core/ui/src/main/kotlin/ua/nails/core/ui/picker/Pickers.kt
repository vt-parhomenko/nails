package ua.nails.core.ui.picker

import androidx.compose.material3.AlertDialog
import androidx.compose.material3.DatePicker
import androidx.compose.material3.DatePickerDialog
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.SelectableDates
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TimePicker
import androidx.compose.material3.rememberDatePickerState
import androidx.compose.material3.rememberTimePickerState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.res.stringResource
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneOffset
import ua.nails.core.model.DayMinute
import ua.nails.core.ui.R

/**
 * Standard Material 3 time picker in a dialog, 24-hour (architecture 1.5). With [isEnd] a picked 00:00 means the end
 * of the day (`24:00`): a working interval may last until midnight, the picker cannot show 24:00.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun TimePickerDialog(
    title: String,
    initial: DayMinute,
    onDismiss: () -> Unit,
    onPick: (DayMinute) -> Unit,
    isEnd: Boolean = false,
) {
    val start = if (initial == DayMinute.END_OF_DAY) DayMinute.MIDNIGHT else initial
    val state = rememberTimePickerState(initialHour = start.hour, initialMinute = start.minute, is24Hour = true)
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(title) },
        text = { TimePicker(state = state) },
        confirmButton = {
            TextButton(onClick = {
                val picked = DayMinute.of(state.hour, state.minute)
                onPick(if (isEnd && picked == DayMinute.MIDNIGHT) DayMinute.END_OF_DAY else picked)
            }) { Text(stringResource(R.string.picker_ok)) }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.picker_back)) } },
    )
}

/** Standard Material 3 date picker in a dialog; dates before [notBefore] cannot be picked. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun DatePickerDialog(
    initial: LocalDate,
    onDismiss: () -> Unit,
    onPick: (LocalDate) -> Unit,
    notBefore: LocalDate? = null,
) {
    // DatePicker works in UTC milliseconds of the date's midnight.
    val selectable = remember(notBefore) {
        object : SelectableDates {
            override fun isSelectableDate(utcTimeMillis: Long): Boolean = notBefore == null || !utcTimeMillis.toDate().isBefore(notBefore)

            override fun isSelectableYear(year: Int): Boolean = notBefore == null || year >= notBefore.year
        }
    }
    val state = rememberDatePickerState(initialSelectedDateMillis = initial.toUtcMillis(), selectableDates = selectable)
    DatePickerDialog(
        onDismissRequest = onDismiss,
        confirmButton = {
            TextButton(onClick = { state.selectedDateMillis?.let { onPick(it.toDate()) } ?: onDismiss() }) {
                Text(stringResource(R.string.picker_ok))
            }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.picker_back)) } },
    ) { DatePicker(state = state) }
}

private fun LocalDate.toUtcMillis(): Long = atStartOfDay(ZoneOffset.UTC).toInstant().toEpochMilli()

private fun Long.toDate(): LocalDate = Instant.ofEpochMilli(this).atZone(ZoneOffset.UTC).toLocalDate()
