package ua.nails.feature.rules

import androidx.compose.foundation.clickable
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
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.filled.Add
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.ListItem
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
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
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.BookingRulesPeriod
import ua.nails.core.model.ConfirmationMode
import ua.nails.core.ui.error.text
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.form.FormSectionTitle
import ua.nails.core.ui.form.NumberField
import ua.nails.core.ui.form.RadioRow
import ua.nails.core.ui.form.SwitchRow
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner
import ua.nails.core.ui.picker.TimePickerDialog

@Composable
fun BookingRulesRoute(viewModel: BookingRulesViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { }
    }
    BookingRulesScreen(
        state = state,
        effects = viewModel.effects,
        onBack = { navigator.goBack() },
        onRetry = viewModel::reload,
        onEdit = viewModel::edit,
        onSave = viewModel::save,
        onOpenPeriod = { navigator.navigate(BookingRulesPeriodKey(it)) },
    )
}

/**
 * «Правила запису» (architecture 10.4): who confirms bookings, which windows clients see (step, compaction, minimum
 * time, horizon), breaks, «будь-який майстер» (studio), reminders, and periods with other rules. A studio master sees
 * them read-only.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun BookingRulesScreen(
    state: BookingRulesUiState,
    effects: Flow<BookingRulesEffect> = emptyFlow(),
    onBack: () -> Unit = {},
    onRetry: () -> Unit = {},
    onEdit: ((RulesForm) -> RulesForm) -> Unit = {},
    onSave: () -> Unit = {},
    onOpenPeriod: (String?) -> Unit = {},
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val spacing = NailsTheme.spacing
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                BookingRulesEffect.Saved -> snackbars.showSnackbar(resources.getString(R.string.saved))
                is BookingRulesEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
                is BookingRulesEffect.ShowText -> snackbars.showSnackbar(effect.text)
            }
        }
    }
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = onBack) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.back)) }
                },
                title = { Text(stringResource(R.string.rules_title)) },
            )
        },
        bottomBar = {
            if (state.isOwner && state.form != null) {
                Surface(color = MaterialTheme.colorScheme.surfaceContainer) {
                    Button(
                        onClick = onSave,
                        enabled = network.canEdit && state.canSave,
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(spacing.medium)
                            .testTag(TAG_RULES_SAVE),
                    ) {
                        if (state.isSaving) ButtonProgress() else Text(stringResource(R.string.action_save))
                    }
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
            val form = state.form
            val today = state.today
            when {
                state.loadError != null && form == null -> StateMessage(state.loadError.text(), actionLabel = stringResource(R.string.retry), onAction = onRetry)
                form == null || today == null -> Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                else -> {
                    if (state.isLoading) LinearProgressIndicator(Modifier.fillMaxWidth())
                    RulesFormContent(state, form, today, enabled = state.isOwner && !state.isSaving, onEdit = onEdit, onOpenPeriod = onOpenPeriod)
                }
            }
        }
    }
}

/** A server message for [field], or the allowed range when the typed number is out of it. */
@Composable
private fun fieldError(state: BookingRulesUiState, form: RulesForm, field: RuleField): String? = state.serverErrors[field]
    ?: if (field in form.invalid) field.range?.let { stringResource(R.string.rules_value_range, it.first, it.last) } else null

@Composable
private fun RulesFormContent(
    state: BookingRulesUiState,
    form: RulesForm,
    today: LocalDate,
    enabled: Boolean,
    onEdit: ((RulesForm) -> RulesForm) -> Unit,
    onOpenPeriod: (String?) -> Unit,
) {
    val spacing = NailsTheme.spacing
    val network = LocalNetworkStatus.current
    var pickingReminder by rememberSaveable { mutableStateOf(false) }
    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(horizontal = spacing.medium)
            .widthIn(max = spacing.formMaxWidth)
            .testTag(TAG_RULES_FORM),
        verticalArrangement = Arrangement.spacedBy(spacing.extraSmall),
    ) {
        if (!state.isOwner) FormHint(stringResource(R.string.rules_owner_only), Modifier.padding(top = spacing.small).testTag(TAG_RULES_OWNER_ONLY))

        FormSectionTitle(stringResource(R.string.rules_confirmation))
        Column(Modifier.selectableGroup()) {
            RadioRow(
                title = stringResource(R.string.rules_confirmation_auto),
                subtitle = stringResource(R.string.rules_confirmation_auto_hint),
                selected = form.confirmation == ConfirmationMode.Auto,
                onSelect = { onEdit { it.copy(confirmation = ConfirmationMode.Auto) } },
                enabled = enabled,
            )
            RadioRow(
                title = stringResource(R.string.rules_confirmation_manual),
                subtitle = stringResource(R.string.rules_confirmation_manual_hint),
                selected = form.confirmation == ConfirmationMode.Manual,
                onSelect = { onEdit { it.copy(confirmation = ConfirmationMode.Manual) } },
                enabled = enabled,
                modifier = Modifier.testTag(TAG_RULES_MANUAL),
            )
        }

        FormSectionTitle(stringResource(R.string.rules_windows))
        Text(stringResource(R.string.rules_step), style = MaterialTheme.typography.bodyLarge)
        Column(Modifier.selectableGroup()) {
            RadioRow(
                title = stringResource(R.string.rules_step_back_to_back),
                subtitle = stringResource(R.string.rules_step_back_to_back_hint),
                selected = form.stepBackToBack,
                onSelect = { onEdit { it.copy(stepBackToBack = true) } },
                enabled = enabled,
            )
            RadioRow(
                title = stringResource(R.string.rules_step_every),
                subtitle = stringResource(R.string.rules_step_every_hint),
                selected = !form.stepBackToBack,
                onSelect = { onEdit { it.copy(stepBackToBack = false) } },
                enabled = enabled,
                modifier = Modifier.testTag(TAG_RULES_STEP_EVERY),
            )
        }
        if (!form.stepBackToBack) {
            NumberField(
                value = form.step,
                onValueChange = { v -> onEdit { it.copy(step = v) } },
                label = stringResource(R.string.rules_step_minutes),
                suffix = stringResource(R.string.minutes_suffix),
                error = fieldError(state, form, RuleField.Step),
                enabled = enabled,
                modifier = Modifier.testTag(TAG_RULES_STEP),
            )
        } else {
            fieldError(state, form, RuleField.Step)?.let { ErrorText(it) }
        }
        SwitchRow(
            title = stringResource(R.string.rules_compaction),
            subtitle = stringResource(R.string.rules_compaction_hint),
            checked = form.compaction,
            onCheckedChange = { on -> onEdit { it.copy(compaction = on) } },
            enabled = enabled,
            modifier = Modifier.testTag(TAG_RULES_COMPACTION),
        )
        if (form.compaction) {
            NumberField(
                value = form.compactionSlots,
                onValueChange = { v -> onEdit { it.copy(compactionSlots = v) } },
                label = stringResource(R.string.rules_compaction_slots),
                error = fieldError(state, form, RuleField.CompactionSlots),
                enabled = enabled,
                maxDigits = 2,
                modifier = Modifier.testTag(TAG_RULES_COMPACTION_SLOTS),
            )
        }
        FormHint(stringResource(R.string.rules_min_lead_hint), Modifier.padding(top = spacing.small))
        NumberField(
            value = form.minLead,
            onValueChange = { v -> onEdit { it.copy(minLead = v) } },
            label = stringResource(R.string.rules_min_lead),
            suffix = stringResource(R.string.minutes_suffix),
            hint = RuleField.MinLead.parse(form.minLead)?.let { stringResource(R.string.rules_lead_value, leadText(it)) },
            error = fieldError(state, form, RuleField.MinLead),
            enabled = enabled,
            modifier = Modifier.testTag(TAG_RULES_MIN_LEAD),
        )
        NumberField(
            value = form.horizon,
            onValueChange = { v -> onEdit { it.copy(horizon = v) } },
            label = stringResource(R.string.rules_horizon),
            suffix = stringResource(R.string.days_suffix),
            hint = stringResource(R.string.rules_horizon_hint),
            error = fieldError(state, form, RuleField.Horizon),
            enabled = enabled,
            maxDigits = 3,
            modifier = Modifier.testTag(TAG_RULES_HORIZON),
        )

        FormSectionTitle(stringResource(R.string.rules_buffers))
        FormHint(stringResource(R.string.rules_buffers_hint))
        Row(horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
            NumberField(
                value = form.bufferBefore,
                onValueChange = { v -> onEdit { it.copy(bufferBefore = v) } },
                label = stringResource(R.string.rules_buffer_before),
                suffix = stringResource(R.string.minutes_suffix),
                error = fieldError(state, form, RuleField.BufferBefore),
                enabled = enabled,
                maxDigits = 3,
                modifier = Modifier.weight(1f),
            )
            NumberField(
                value = form.bufferAfter,
                onValueChange = { v -> onEdit { it.copy(bufferAfter = v) } },
                label = stringResource(R.string.rules_buffer_after),
                suffix = stringResource(R.string.minutes_suffix),
                error = fieldError(state, form, RuleField.BufferAfter),
                enabled = enabled,
                maxDigits = 3,
                modifier = Modifier
                    .weight(1f)
                    .testTag(TAG_RULES_BUFFER_AFTER),
            )
        }
        if (state.isStudio) {
            SwitchRow(
                title = stringResource(R.string.rules_any_staff),
                subtitle = stringResource(R.string.rules_any_staff_hint),
                checked = form.allowAnyStaff,
                onCheckedChange = { on -> onEdit { it.copy(allowAnyStaff = on) } },
                enabled = enabled,
                modifier = Modifier.testTag(TAG_RULES_ANY_STAFF),
            )
        }

        FormSectionTitle(stringResource(R.string.rules_reminders))
        SwitchRow(
            title = stringResource(R.string.rules_reminders_switch),
            subtitle = stringResource(R.string.rules_reminders_hint),
            checked = form.reminders,
            onCheckedChange = { on -> onEdit { it.copy(reminders = on) } },
            enabled = enabled,
        )
        if (form.reminders) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
                Text(stringResource(R.string.rules_reminder_time), style = MaterialTheme.typography.bodyLarge)
                OutlinedButton(onClick = { pickingReminder = true }, enabled = enabled) { Text(form.reminderTime.toString()) }
            }
            state.serverErrors[RuleField.ReminderTime]?.let { ErrorText(it) }
        }

        Row(verticalAlignment = Alignment.CenterVertically) {
            FormSectionTitle(stringResource(R.string.rules_periods), Modifier.weight(1f))
            if (state.isOwner) {
                TextButton(
                    onClick = { onOpenPeriod(null) },
                    enabled = network.canEdit,
                    modifier = Modifier.testTag(TAG_RULES_PERIOD_ADD),
                ) {
                    Icon(Icons.Filled.Add, contentDescription = null)
                    Text(stringResource(R.string.rules_period_add))
                }
            }
        }
        FormHint(stringResource(R.string.rules_periods_hint))
        if (state.periods.isEmpty()) {
            Text(
                stringResource(R.string.rules_periods_empty),
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.padding(vertical = spacing.small),
            )
        }
        state.periods.forEach { period ->
            PeriodItem(period, today, state.isStudio, onClick = if (state.isOwner) ({ onOpenPeriod(period.id) }) else null)
            HorizontalDivider()
        }
    }
    if (pickingReminder) {
        TimePickerDialog(
            title = stringResource(R.string.rules_reminder_time),
            initial = form.reminderTime,
            onDismiss = { pickingReminder = false },
            onPick = { time ->
                pickingReminder = false
                onEdit { it.copy(reminderTime = time) }
            },
        )
    }
}

@Composable
private fun PeriodItem(period: BookingRulesPeriod, today: LocalDate, isStudio: Boolean, onClick: (() -> Unit)?) {
    val dates = period.dateTo?.let { datesText(period.dateFrom, it, today) }
        ?: stringResource(R.string.rules_period_dates, UkFormats.dayMonth(period.dateFrom, today), stringResource(R.string.rules_period_open_end))
    ListItem(
        modifier = Modifier
            .then(if (onClick != null) Modifier.clickable(onClick = onClick) else Modifier)
            .testTag(TAG_RULES_PERIOD_PREFIX + period.id),
        supportingContent = { Text(overridesText(period.rules, isStudio)) },
    ) {
        Text(dates)
    }
}

internal const val TAG_RULES_FORM = "rules_form"
internal const val TAG_RULES_SAVE = "rules_save"
internal const val TAG_RULES_OWNER_ONLY = "rules_owner_only"
internal const val TAG_RULES_MANUAL = "rules_manual"
internal const val TAG_RULES_STEP_EVERY = "rules_step_every"
internal const val TAG_RULES_STEP = "rules_step"
internal const val TAG_RULES_COMPACTION = "rules_compaction"
internal const val TAG_RULES_COMPACTION_SLOTS = "rules_compaction_slots"
internal const val TAG_RULES_MIN_LEAD = "rules_min_lead"
internal const val TAG_RULES_HORIZON = "rules_horizon"
internal const val TAG_RULES_BUFFER_AFTER = "rules_buffer_after"
internal const val TAG_RULES_ANY_STAFF = "rules_any_staff"
internal const val TAG_RULES_PERIOD_ADD = "rules_period_add"
internal const val TAG_RULES_PERIOD_PREFIX = "rules_period_"
