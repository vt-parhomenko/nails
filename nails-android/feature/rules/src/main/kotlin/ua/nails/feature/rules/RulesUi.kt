package ua.nails.feature.rules

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.widthIn
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Close
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import java.time.LocalDate
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.DayMinute
import ua.nails.core.model.IntervalKind
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.picker.DatePickerDialog
import ua.nails.core.ui.picker.TimePickerDialog

/**
 * One row of working time or a break: «Робота  [09:00] – [18:00]  ×». Times open the standard time picker; an end
 * not after the start, or the server's message for this row, is shown under it.
 */
@Composable
internal fun IntervalRowEditor(
    row: IntervalRow,
    error: String?,
    enabled: Boolean,
    onStart: (DayMinute) -> Unit,
    onEnd: (DayMinute) -> Unit,
    onRemove: () -> Unit,
    modifier: Modifier = Modifier,
) {
    var picking by rememberSaveable { mutableStateOf<Boolean?>(null) }
    val spacing = NailsTheme.spacing
    Column(modifier.testTag(TAG_ROW_PREFIX + row.key)) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
            Text(
                stringResource(if (row.kind == IntervalKind.Work) R.string.interval_work else R.string.interval_break),
                style = MaterialTheme.typography.bodyMedium,
                color = if (row.kind == IntervalKind.Work) MaterialTheme.colorScheme.onSurface else MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.widthIn(min = spacing.formLabelWidth),
            )
            OutlinedButton(onClick = { picking = true }, enabled = enabled, modifier = Modifier.testTag(TAG_ROW_START_PREFIX + row.key)) {
                Text(row.start.toString())
            }
            Text("–")
            OutlinedButton(onClick = { picking = false }, enabled = enabled, modifier = Modifier.testTag(TAG_ROW_END_PREFIX + row.key)) {
                Text(row.end.toString())
            }
            IconButton(onClick = onRemove, enabled = enabled, modifier = Modifier.testTag(TAG_ROW_REMOVE_PREFIX + row.key)) {
                Icon(Icons.Filled.Close, contentDescription = stringResource(R.string.interval_remove))
            }
        }
        val message = error ?: if (!row.isValid) stringResource(R.string.interval_end_after_start) else null
        message?.let {
            Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.error, modifier = Modifier.testTag(TAG_ROW_ERROR_PREFIX + row.key))
        }
    }
    when (picking) {
        true -> TimePickerDialog(
            title = stringResource(R.string.interval_start),
            initial = row.start,
            onDismiss = { picking = null },
            onPick = {
                picking = null
                onStart(it)
            },
        )
        false -> TimePickerDialog(
            title = stringResource(R.string.interval_end),
            initial = row.end,
            onDismiss = { picking = null },
            onPick = {
                picking = null
                onEnd(it)
            },
            isEnd = true,
        )
        null -> Unit
    }
}

/** «З  [8 грудня]»: a date that opens the standard date picker; no dates before [notBefore]. */
@Composable
internal fun DateField(
    label: String,
    date: LocalDate,
    today: LocalDate,
    enabled: Boolean,
    onPick: (LocalDate) -> Unit,
    modifier: Modifier = Modifier,
    notBefore: LocalDate? = today,
) {
    var picking by rememberSaveable { mutableStateOf(false) }
    Row(
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small),
        modifier = modifier,
    ) {
        Text(label, style = MaterialTheme.typography.bodyLarge, modifier = Modifier.widthIn(min = NailsTheme.spacing.formLabelWidth))
        OutlinedButton(onClick = { picking = true }, enabled = enabled) { Text(UkFormats.weekdayDayMonth(date, today)) }
    }
    if (picking) {
        DatePickerDialog(
            initial = date,
            onDismiss = { picking = false },
            onPick = {
                picking = false
                onPick(it)
            },
            notBefore = notBefore,
        )
    }
}

/** A field error of the server or of the form, under a group. */
@Composable
internal fun ErrorText(text: String, modifier: Modifier = Modifier) {
    Text(text, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.error, modifier = modifier)
}

internal const val TAG_ROW_PREFIX = "interval_row_"
internal const val TAG_ROW_START_PREFIX = "interval_start_"
internal const val TAG_ROW_END_PREFIX = "interval_end_"
internal const val TAG_ROW_REMOVE_PREFIX = "interval_remove_"
internal const val TAG_ROW_ERROR_PREFIX = "interval_error_"
