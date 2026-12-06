package ua.nails.feature.rules

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.Close
import androidx.compose.material3.Button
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
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.DayMinute
import ua.nails.core.model.IntervalKind
import ua.nails.core.ui.error.text
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.form.SwitchRow
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner

@Composable
fun WeeklyTemplateRoute(key: WeeklyTemplateKey) {
    val viewModel = hiltViewModel<WeeklyTemplateViewModel, WeeklyTemplateViewModel.Factory>(creationCallback = { it.create(key) })
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    WeeklyTemplateScreen(
        state = state,
        effects = viewModel.effects,
        actions = TemplateActions(
            onClose = { navigator.goBack() },
            onSaved = { navigator.goBack() },
            onRetry = viewModel::load,
            onValidFrom = viewModel::setValidFrom,
            onWorking = viewModel::setWorking,
            onAddRow = viewModel::addRow,
            onRemoveRow = viewModel::removeRow,
            onStart = viewModel::setStart,
            onEnd = viewModel::setEnd,
            onSave = viewModel::save,
        ),
    )
}

/** Callbacks of the template editor. */
class TemplateActions(
    val onClose: () -> Unit = {},
    val onSaved: () -> Unit = {},
    val onRetry: () -> Unit = {},
    val onValidFrom: (LocalDate) -> Unit = {},
    val onWorking: (DayOfWeek, Boolean) -> Unit = { _, _ -> },
    val onAddRow: (DayOfWeek, IntervalKind) -> Unit = { _, _ -> },
    val onRemoveRow: (DayOfWeek, Int) -> Unit = { _, _ -> },
    val onStart: (DayOfWeek, Int, DayMinute) -> Unit = { _, _, _ -> },
    val onEnd: (DayOfWeek, Int, DayMinute) -> Unit = { _, _, _ -> },
    val onSave: () -> Unit = {},
)

/**
 * The weekly template editor (architecture 10.4): «Діє з», then each day of the week with «Працюю» and its intervals
 * and breaks; one «Зберегти» at the bottom. Saving needs the server.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun WeeklyTemplateScreen(
    state: WeeklyTemplateUiState,
    effects: Flow<WeeklyTemplateEffect> = emptyFlow(),
    actions: TemplateActions = TemplateActions(),
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val spacing = NailsTheme.spacing
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                WeeklyTemplateEffect.Saved -> actions.onSaved()
                is WeeklyTemplateEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
            }
        }
    }
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = actions.onClose) { Icon(Icons.Filled.Close, contentDescription = stringResource(R.string.form_close)) }
                },
                title = { Text(stringResource(R.string.template_title)) },
            )
        },
        bottomBar = {
            Surface(color = MaterialTheme.colorScheme.surfaceContainer) {
                Button(
                    onClick = actions.onSave,
                    enabled = network.canEdit && state.canSave,
                    modifier = Modifier
                        .fillMaxWidth()
                        .padding(spacing.medium)
                        .testTag(TAG_TEMPLATE_SAVE),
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
                .fillMaxSize(),
        ) {
            if (!network.isOnline) OfflineBanner(updatedAt = null, zone = ZoneId.systemDefault(), today = LocalDate.now())
            val today = state.today
            val validFrom = state.validFrom
            when {
                state.loadError != null -> StateMessage(state.loadError.text(), actionLabel = stringResource(R.string.retry), onAction = actions.onRetry)
                state.isLoading || today == null || validFrom == null ->
                    Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                else -> Column(
                    modifier = Modifier
                        .fillMaxSize()
                        .verticalScroll(rememberScrollState())
                        .padding(spacing.medium)
                        .widthIn(max = spacing.formMaxWidth)
                        .testTag(TAG_TEMPLATE_FORM),
                    verticalArrangement = Arrangement.spacedBy(spacing.small),
                ) {
                    DateField(
                        label = stringResource(R.string.template_valid_from),
                        date = validFrom,
                        today = today,
                        enabled = !state.isSaving,
                        onPick = actions.onValidFrom,
                    )
                    state.replacedLater.forEach { later ->
                        Text(
                            stringResource(R.string.template_replaces_later, UkFormats.dayMonth(later.validFrom, today)),
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.tertiary,
                        )
                    }
                    state.formErrors.forEach { ErrorText(it, Modifier.testTag(TAG_TEMPLATE_FORM_ERROR)) }
                    FormHint(stringResource(R.string.template_hint))
                    DayOfWeek.entries.forEach { day ->
                        HorizontalDivider()
                        DayEditor(day, state, enabled = !state.isSaving, actions = actions)
                    }
                }
            }
        }
    }
}

@Composable
private fun DayEditor(day: DayOfWeek, state: WeeklyTemplateUiState, enabled: Boolean, actions: TemplateActions) {
    val spacing = NailsTheme.spacing
    val working = state.isWorking(day)
    Column(Modifier.testTag(TAG_DAY_PREFIX + day.name), verticalArrangement = Arrangement.spacedBy(spacing.extraSmall)) {
        SwitchRow(
            title = day.fullName(),
            subtitle = if (working) null else stringResource(R.string.schedule_day_off),
            checked = working,
            onCheckedChange = { actions.onWorking(day, it) },
            enabled = enabled,
            modifier = Modifier.testTag(TAG_DAY_SWITCH_PREFIX + day.name),
        )
        state.rows(day).ordered().forEach { row ->
            IntervalRowEditor(
                row = row,
                error = state.rowErrors[row.key],
                enabled = enabled,
                onStart = { actions.onStart(day, row.key, it) },
                onEnd = { actions.onEnd(day, row.key, it) },
                onRemove = { actions.onRemoveRow(day, row.key) },
            )
        }
        if (working) {
            Row(horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
                TextButton(onClick = { actions.onAddRow(day, IntervalKind.Work) }, enabled = enabled) {
                    Icon(Icons.Filled.Add, contentDescription = null)
                    Text(stringResource(R.string.template_add_work))
                }
                TextButton(
                    onClick = { actions.onAddRow(day, IntervalKind.Break) },
                    enabled = enabled,
                    modifier = Modifier.testTag(TAG_DAY_ADD_BREAK_PREFIX + day.name),
                ) {
                    Icon(Icons.Filled.Add, contentDescription = null)
                    Text(stringResource(R.string.template_add_break))
                }
            }
        }
    }
}

internal const val TAG_TEMPLATE_FORM = "template_form"
internal const val TAG_TEMPLATE_SAVE = "template_save"
internal const val TAG_TEMPLATE_FORM_ERROR = "template_form_error"
internal const val TAG_DAY_PREFIX = "template_day_"
internal const val TAG_DAY_SWITCH_PREFIX = "template_day_switch_"
internal const val TAG_DAY_ADD_BREAK_PREFIX = "template_day_add_break_"
