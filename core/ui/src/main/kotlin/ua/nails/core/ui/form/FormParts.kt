package ua.nails.core.ui.form

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.RadioButton
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.input.KeyboardType
import ua.nails.core.designsystem.theme.NailsTheme

// Standard Material 3 form rows shared by the settings-like screens (services, schedule, booking rules;
// architecture 1.5): no custom styling, sizes and colors only from the theme.

/** A titled group of a long form. */
@Composable
fun FormSectionTitle(text: String, modifier: Modifier = Modifier) {
    Text(
        text = text,
        style = MaterialTheme.typography.titleSmall,
        color = MaterialTheme.colorScheme.primary,
        modifier = modifier.padding(top = NailsTheme.spacing.medium, bottom = NailsTheme.spacing.extraSmall),
    )
}

/** A hint under a group or a field, in the secondary text color. */
@Composable
fun FormHint(text: String, modifier: Modifier = Modifier) {
    Text(
        text = text,
        style = MaterialTheme.typography.bodySmall,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
        modifier = modifier,
    )
}

/** A whole-number field (minutes, days, hryvnias): digits only; [error] replaces [hint] under it. */
@Composable
fun NumberField(
    value: String,
    onValueChange: (String) -> Unit,
    label: String,
    modifier: Modifier = Modifier,
    suffix: String? = null,
    hint: String? = null,
    error: String? = null,
    enabled: Boolean = true,
    placeholder: String? = null,
    maxDigits: Int = MAX_DIGITS,
    decimal: Boolean = false,
) {
    OutlinedTextField(
        value = value,
        onValueChange = { typed ->
            val cleaned = if (decimal) typed.filter { it.isDigit() || it == ',' || it == '.' } else typed.filter(Char::isDigit)
            if (cleaned.count(Char::isDigit) <= maxDigits) onValueChange(cleaned)
        },
        label = { Text(label) },
        suffix = suffix?.let { { Text(it) } },
        placeholder = placeholder?.let { { Text(it) } },
        isError = error != null,
        supportingText = (error ?: hint)?.let { { Text(it) } },
        enabled = enabled,
        singleLine = true,
        keyboardOptions = KeyboardOptions(keyboardType = if (decimal) KeyboardType.Decimal else KeyboardType.Number),
        modifier = modifier.fillMaxWidth(),
    )
}

/** A setting that is on or off, with an optional explanation under the title. */
@Composable
fun SwitchRow(
    title: String,
    checked: Boolean,
    onCheckedChange: (Boolean) -> Unit,
    modifier: Modifier = Modifier,
    subtitle: String? = null,
    enabled: Boolean = true,
) {
    Row(
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(NailsTheme.spacing.medium),
        modifier = modifier
            .fillMaxWidth()
            .toggleable(value = checked, enabled = enabled, role = Role.Switch, onValueChange = onCheckedChange)
            .padding(vertical = NailsTheme.spacing.small),
    ) {
        Column(Modifier.weight(1f)) {
            Text(title, style = MaterialTheme.typography.bodyLarge)
            subtitle?.let { FormHint(it) }
        }
        Switch(checked = checked, onCheckedChange = null, enabled = enabled)
    }
}

/** One option of a single choice; [leading] — an optional sample between the radio button and the title. */
@Composable
fun RadioRow(
    title: String,
    selected: Boolean,
    onSelect: () -> Unit,
    modifier: Modifier = Modifier,
    subtitle: String? = null,
    enabled: Boolean = true,
    leading: (@Composable () -> Unit)? = null,
) {
    Row(
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small),
        modifier = modifier
            .fillMaxWidth()
            .selectable(selected = selected, enabled = enabled, role = Role.RadioButton, onClick = onSelect)
            .padding(vertical = NailsTheme.spacing.extraSmall),
    ) {
        RadioButton(selected = selected, onClick = null, enabled = enabled)
        leading?.invoke()
        Column {
            Text(title, style = MaterialTheme.typography.bodyLarge)
            subtitle?.let { FormHint(it) }
        }
    }
}

private const val MAX_DIGITS = 6
