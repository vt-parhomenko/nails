package ua.nails.feature.schedule

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.selection.toggleable
import androidx.compose.material3.Checkbox
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.RadioButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import java.math.BigDecimal
import ua.nails.core.model.CancelReason

/**
 * «Повідомити клієнта» (architecture 10.4). The server stores the choice; the message itself goes out when the
 * client channels arrive (stage 2), which the hint says honestly.
 */
@Composable
internal fun NotifyClientRow(checked: Boolean, onChange: (Boolean) -> Unit, modifier: Modifier = Modifier) {
    Column(modifier) {
        Row(
            verticalAlignment = Alignment.CenterVertically,
            modifier = Modifier
                .fillMaxWidth()
                .toggleable(value = checked, role = Role.Checkbox, onValueChange = onChange)
                .testTag(TAG_NOTIFY_CLIENT),
        ) {
            Checkbox(checked = checked, onCheckedChange = null)
            Text(stringResource(R.string.notify_client))
        }
        Text(
            stringResource(R.string.notify_client_hint),
            style = MaterialTheme.typography.bodySmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
}

@Composable
internal fun CancelReasonPicker(selected: CancelReason, onChange: (CancelReason) -> Unit) {
    Column(Modifier.selectableGroup()) {
        CancelReason.entries.forEach { reason ->
            Row(
                verticalAlignment = Alignment.CenterVertically,
                modifier = Modifier
                    .fillMaxWidth()
                    .selectable(selected = reason == selected, role = Role.RadioButton, onClick = { onChange(reason) })
                    .testTag(TAG_CANCEL_REASON_PREFIX + reason.name),
            ) {
                RadioButton(selected = reason == selected, onClick = null)
                Text(stringResource(reason.choiceRes()))
            }
        }
    }
}

private fun CancelReason.choiceRes(): Int = when (this) {
    CancelReason.ClientCancelled -> R.string.cancel_choice_client
    CancelReason.MasterUnavailable -> R.string.cancel_choice_master
    CancelReason.Other -> R.string.cancel_choice_other
}

/**
 * "650", "650,50", "1 250.5" → kopiyky; null for anything else, a negative amount, more than two decimals or more
 * than the server allows (1 000 000 ₴, architecture 7.19).
 */
fun parseHryvnias(input: String): Long? {
    val normalized = input.filterNot { it.isWhitespace() || it == ' ' || it == ' ' }.replace(',', '.')
    if (normalized.isEmpty() || !AMOUNT.matches(normalized)) return null
    val kopiyky = BigDecimal(normalized).movePointRight(2).longValueExact()
    return kopiyky.takeIf { it in 0..MAX_AMOUNT_MINOR }
}

private val AMOUNT = Regex("""\d{1,9}(\.\d{1,2})?""")
private const val MAX_AMOUNT_MINOR = 100_000_000L

internal const val TAG_NOTIFY_CLIENT = "notify_client"
internal const val TAG_CANCEL_REASON_PREFIX = "cancel_reason_"
