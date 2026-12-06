package ua.nails.feature.rules

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Close
import androidx.compose.material.icons.filled.Delete
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.Checkbox
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.BookingRules
import ua.nails.core.model.ConfirmationMode
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.text
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.form.NumberField
import ua.nails.core.ui.form.RadioRow
import ua.nails.core.ui.form.SwitchRow
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner

@Composable
fun BookingRulesPeriodRoute(key: BookingRulesPeriodKey) {
    val viewModel = hiltViewModel<BookingRulesPeriodViewModel, BookingRulesPeriodViewModel.Factory>(creationCallback = { it.create(key) })
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    BookingRulesPeriodScreen(
        state = state,
        effects = viewModel.effects,
        onClose = { navigator.goBack() },
        onDone = { navigator.goBack() },
        onRetry = viewModel::load,
        onDateFrom = viewModel::setDateFrom,
        onDateTo = viewModel::setDateTo,
        onEdit = viewModel::edit,
        onSave = viewModel::save,
        onDelete = viewModel::delete,
    )
}

/**
 * A period with other booking rules (architecture 10.4): dates (or no end), then every rule with «Інакше в цей
 * період» — unticked rules stay as in the general rules, shown next to them.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun BookingRulesPeriodScreen(
    state: BookingRulesPeriodUiState,
    effects: Flow<BookingRulesPeriodEffect> = emptyFlow(),
    onClose: () -> Unit = {},
    onDone: () -> Unit = {},
    onRetry: () -> Unit = {},
    onDateFrom: (LocalDate) -> Unit = {},
    onDateTo: (LocalDate?) -> Unit = {},
    onEdit: ((OverridesForm) -> OverridesForm) -> Unit = {},
    onSave: () -> Unit = {},
    onDelete: () -> Unit = {},
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val spacing = NailsTheme.spacing
    var confirmDelete by rememberSaveable { mutableStateOf(false) }
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                BookingRulesPeriodEffect.Done -> onDone()
                is BookingRulesPeriodEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
                is BookingRulesPeriodEffect.ShowText -> snackbars.showSnackbar(effect.text)
            }
        }
    }
    val busy = state.isSaving || state.isDeleting
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = onClose) { Icon(Icons.Filled.Close, contentDescription = stringResource(R.string.form_close)) }
                },
                title = { Text(stringResource(if (state.isNew) R.string.period_new_title else R.string.period_edit_title)) },
                actions = {
                    if (state.base != null) {
                        IconButton(onClick = { confirmDelete = true }, enabled = network.canEdit && !busy, modifier = Modifier.testTag(TAG_PERIOD_DELETE)) {
                            if (state.isDeleting) ButtonProgress() else Icon(Icons.Filled.Delete, contentDescription = stringResource(R.string.action_delete))
                        }
                    }
                },
            )
        },
        bottomBar = {
            Surface(color = MaterialTheme.colorScheme.surfaceContainer) {
                Button(
                    onClick = onSave,
                    enabled = network.canEdit && state.canSave,
                    modifier = Modifier
                        .fillMaxWidth()
                        .padding(spacing.medium)
                        .testTag(TAG_PERIOD_SAVE),
                ) {
                    if (state.isSaving) ButtonProgress() else Text(stringResource(R.string.action_save))
                }
            }
        },
        snackbarHost = { SnackbarHost(snackbars) },
    ) { padding ->
        Column(
            Modifier
                .padding(padding)
                .fillMaxSize()
                .imePadding(),
        ) {
            if (!network.isOnline) OfflineBanner(updatedAt = null, zone = ZoneId.systemDefault(), today = LocalDate.now())
            val today = state.today
            val from = state.dateFrom
            val general = state.general
            when {
                state.loadError != null -> StateMessage(
                    text = if (state.loadError == UserError.NotFound) stringResource(R.string.period_not_found) else state.loadError.text(),
                    actionLabel = stringResource(R.string.retry),
                    onAction = onRetry,
                )
                state.isLoading || today == null || from == null || general == null ->
                    Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                else -> Column(
                    modifier = Modifier
                        .fillMaxSize()
                        .verticalScroll(rememberScrollState())
                        .padding(spacing.medium)
                        .widthIn(max = spacing.formMaxWidth)
                        .testTag(TAG_PERIOD_FORM),
                    verticalArrangement = Arrangement.spacedBy(spacing.small),
                ) {
                    DateField(stringResource(R.string.exception_date_from), from, today, enabled = !busy, onPick = onDateFrom)
                    state.serverErrors[RuleField.DateFrom]?.let { ErrorText(it, Modifier.testTag(TAG_PERIOD_DATE_ERROR)) }
                    SwitchRow(
                        title = stringResource(R.string.period_open_ended),
                        checked = state.dateTo == null,
                        onCheckedChange = { open -> onDateTo(if (open) null else from) },
                        enabled = !busy,
                        modifier = Modifier.testTag(TAG_PERIOD_OPEN_ENDED),
                    )
                    state.dateTo?.let { to ->
                        DateField(stringResource(R.string.exception_date_to), to, today, enabled = !busy, onPick = onDateTo, notBefore = maxOf(from, today))
                    }
                    state.serverErrors[RuleField.DateTo]?.let { ErrorText(it) }
                    FormHint(stringResource(R.string.period_hint))
                    PeriodRules(state, general, enabled = !busy, onEdit = onEdit)
                    if (!state.hasRule) ErrorText(stringResource(R.string.period_need_rule), Modifier.testTag(TAG_PERIOD_NEED_RULE))
                    state.serverErrors[RuleField.Rules]?.let { ErrorText(it) }
                }
            }
        }
    }
    if (confirmDelete) {
        AlertDialog(
            onDismissRequest = { confirmDelete = false },
            title = { Text(stringResource(R.string.period_delete_title)) },
            text = { Text(stringResource(R.string.period_delete_text)) },
            confirmButton = {
                TextButton(
                    onClick = {
                        confirmDelete = false
                        onDelete()
                    },
                    modifier = Modifier.testTag(TAG_PERIOD_DELETE_CONFIRM),
                ) { Text(stringResource(R.string.action_delete)) }
            },
            dismissButton = { TextButton(onClick = { confirmDelete = false }) { Text(stringResource(R.string.action_cancel)) } },
        )
    }
}

@Composable
private fun PeriodRules(state: BookingRulesPeriodUiState, general: BookingRules, enabled: Boolean, onEdit: ((OverridesForm) -> OverridesForm) -> Unit) {
    val form = state.form
    val generalForm = RulesForm.of(general)

    OverrideRow(
        title = stringResource(R.string.rules_confirmation),
        general = stringResource(if (general.confirmationMode == ConfirmationMode.Manual) R.string.rules_confirmation_manual else R.string.rules_confirmation_auto),
        overridden = form.confirmation != null,
        onOverride = { on -> onEdit { it.copy(confirmation = if (on) general.confirmationMode else null) } },
        enabled = enabled,
        tag = TAG_OVERRIDE_PREFIX + RuleField.Confirmation.name,
    ) {
        Column(Modifier.selectableGroup()) {
            ConfirmationMode.entries.forEach { mode ->
                RadioRow(
                    title = stringResource(if (mode == ConfirmationMode.Manual) R.string.rules_confirmation_manual else R.string.rules_confirmation_auto),
                    selected = form.confirmation == mode,
                    onSelect = { onEdit { it.copy(confirmation = mode) } },
                    enabled = enabled,
                    modifier = Modifier.testTag(TAG_PERIOD_CONFIRMATION_PREFIX + mode.name),
                )
            }
        }
    }
    OverrideRow(
        title = stringResource(R.string.rules_step),
        general = general.slotStepMinutes?.let { stringResource(R.string.summary_step, it) } ?: stringResource(R.string.rules_step_back_to_back),
        overridden = form.step != null,
        onOverride = { on -> onEdit { it.copy(step = if (on) (general.slotStepMinutes ?: RulesForm.DEFAULT_STEP).toString() else null) } },
        enabled = enabled,
        tag = TAG_OVERRIDE_PREFIX + RuleField.Step.name,
    ) {
        NumberField(
            value = form.step.orEmpty(),
            onValueChange = { v -> onEdit { it.copy(step = v) } },
            label = stringResource(R.string.rules_step_minutes),
            suffix = stringResource(R.string.minutes_suffix),
            error = overrideError(state, RuleField.Step),
            enabled = enabled,
        )
    }
    OverrideRow(
        title = stringResource(R.string.rules_compaction),
        general = if (general.compactionEnabled) {
            stringResource(R.string.summary_compaction_on, general.compactionSlots)
        } else {
            stringResource(R.string.summary_compaction_off)
        },
        overridden = form.compaction != null,
        onOverride = { on ->
            onEdit { it.copy(compaction = if (on) general.compactionEnabled else null, compactionSlots = if (on) generalForm.compactionSlots else null) }
        },
        enabled = enabled,
        tag = TAG_OVERRIDE_PREFIX + RuleField.Compaction.name,
    ) {
        SwitchRow(
            title = stringResource(R.string.rules_compaction),
            checked = form.compaction == true,
            onCheckedChange = { on -> onEdit { it.copy(compaction = on, compactionSlots = it.compactionSlots ?: generalForm.compactionSlots) } },
            enabled = enabled,
        )
        if (form.compaction == true) {
            NumberField(
                value = form.compactionSlots.orEmpty(),
                onValueChange = { v -> onEdit { it.copy(compactionSlots = v) } },
                label = stringResource(R.string.rules_compaction_slots),
                error = overrideError(state, RuleField.CompactionSlots),
                enabled = enabled,
                maxDigits = 2,
            )
        }
    }
    OverrideRow(
        title = stringResource(R.string.rules_min_lead),
        general = leadText(general.minLeadMinutes),
        overridden = form.minLead != null,
        onOverride = { on -> onEdit { it.copy(minLead = if (on) generalForm.minLead else null) } },
        enabled = enabled,
        tag = TAG_OVERRIDE_PREFIX + RuleField.MinLead.name,
    ) {
        NumberField(
            value = form.minLead.orEmpty(),
            onValueChange = { v -> onEdit { it.copy(minLead = v) } },
            label = stringResource(R.string.rules_min_lead),
            suffix = stringResource(R.string.minutes_suffix),
            hint = RuleField.MinLead.parse(form.minLead)?.let { stringResource(R.string.rules_lead_value, leadText(it)) },
            error = overrideError(state, RuleField.MinLead),
            enabled = enabled,
            modifier = Modifier.testTag(TAG_PERIOD_MIN_LEAD),
        )
    }
    OverrideRow(
        title = stringResource(R.string.rules_horizon),
        general = stringResource(R.string.summary_horizon, general.horizonDays),
        overridden = form.horizon != null,
        onOverride = { on -> onEdit { it.copy(horizon = if (on) generalForm.horizon else null) } },
        enabled = enabled,
        tag = TAG_OVERRIDE_PREFIX + RuleField.Horizon.name,
    ) {
        NumberField(
            value = form.horizon.orEmpty(),
            onValueChange = { v -> onEdit { it.copy(horizon = v) } },
            label = stringResource(R.string.rules_horizon),
            suffix = stringResource(R.string.days_suffix),
            error = overrideError(state, RuleField.Horizon),
            enabled = enabled,
            maxDigits = 3,
        )
    }
    OverrideRow(
        title = stringResource(R.string.rules_buffers),
        general = stringResource(R.string.summary_buffers, general.bufferBeforeMin.toString(), general.bufferAfterMin.toString()),
        overridden = form.bufferBefore != null || form.bufferAfter != null,
        onOverride = { on -> onEdit { it.copy(bufferBefore = if (on) generalForm.bufferBefore else null, bufferAfter = if (on) generalForm.bufferAfter else null) } },
        enabled = enabled,
        tag = TAG_OVERRIDE_PREFIX + RuleField.BufferAfter.name,
    ) {
        Row(horizontalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small)) {
            NumberField(
                value = form.bufferBefore.orEmpty(),
                onValueChange = { v -> onEdit { it.copy(bufferBefore = v) } },
                label = stringResource(R.string.rules_buffer_before),
                suffix = stringResource(R.string.minutes_suffix),
                error = overrideError(state, RuleField.BufferBefore),
                enabled = enabled,
                maxDigits = 3,
                modifier = Modifier.weight(1f),
            )
            NumberField(
                value = form.bufferAfter.orEmpty(),
                onValueChange = { v -> onEdit { it.copy(bufferAfter = v) } },
                label = stringResource(R.string.rules_buffer_after),
                suffix = stringResource(R.string.minutes_suffix),
                error = overrideError(state, RuleField.BufferAfter),
                enabled = enabled,
                maxDigits = 3,
                modifier = Modifier.weight(1f),
            )
        }
    }
    if (state.isStudio) {
        OverrideRow(
            title = stringResource(R.string.rules_any_staff),
            general = stringResource(if (general.allowAnyStaff) R.string.summary_any_staff_on else R.string.summary_any_staff_off),
            overridden = form.allowAnyStaff != null,
            onOverride = { on -> onEdit { it.copy(allowAnyStaff = if (on) general.allowAnyStaff else null) } },
            enabled = enabled,
            tag = TAG_OVERRIDE_PREFIX + RuleField.AnyStaff.name,
        ) {
            SwitchRow(
                title = stringResource(R.string.rules_any_staff),
                checked = form.allowAnyStaff == true,
                onCheckedChange = { on -> onEdit { it.copy(allowAnyStaff = on) } },
                enabled = enabled,
            )
        }
    }
}

/** A server message for [field], or the allowed range when the typed number is out of it. */
@Composable
private fun overrideError(state: BookingRulesPeriodUiState, field: RuleField): String? = state.serverErrors[field]
    ?: if (field in state.form.invalid) field.range?.let { stringResource(R.string.rules_value_range, it.first, it.last) } else null

/**
 * «☐ Мінімальний час до запису · Загальне: 1 год»: ticked, the rule differs in the period and [content] sets the value.
 */
@Composable
private fun OverrideRow(
    title: String,
    general: String,
    overridden: Boolean,
    onOverride: (Boolean) -> Unit,
    enabled: Boolean,
    tag: String,
    content: @Composable () -> Unit,
) {
    HorizontalDivider()
    Row(
        verticalAlignment = Alignment.CenterVertically,
        modifier = Modifier
            .fillMaxWidth()
            .toggleable(value = overridden, enabled = enabled, role = Role.Checkbox, onValueChange = onOverride)
            .testTag(tag),
    ) {
        Checkbox(checked = overridden, onCheckedChange = null, enabled = enabled)
        Column(Modifier.weight(1f)) {
            Text(title, style = MaterialTheme.typography.bodyLarge)
            FormHint(if (overridden) stringResource(R.string.period_override) else stringResource(R.string.period_general_value, general))
        }
    }
    if (overridden) content()
}

internal const val TAG_PERIOD_FORM = "period_form"
internal const val TAG_PERIOD_SAVE = "period_save"
internal const val TAG_PERIOD_DELETE = "period_delete"
internal const val TAG_PERIOD_DELETE_CONFIRM = "period_delete_confirm"
internal const val TAG_PERIOD_OPEN_ENDED = "period_open_ended"
internal const val TAG_PERIOD_DATE_ERROR = "period_date_error"
internal const val TAG_PERIOD_NEED_RULE = "period_need_rule"
internal const val TAG_PERIOD_MIN_LEAD = "period_min_lead"
internal const val TAG_PERIOD_CONFIRMATION_PREFIX = "period_confirmation_"
internal const val TAG_OVERRIDE_PREFIX = "period_override_"
