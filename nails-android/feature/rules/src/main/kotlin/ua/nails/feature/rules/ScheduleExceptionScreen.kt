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
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.Close
import androidx.compose.material.icons.filled.Delete
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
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
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.DayMinute
import ua.nails.core.model.ExceptionMode
import ua.nails.core.model.IntervalKind
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.text
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.form.FormSectionTitle
import ua.nails.core.ui.form.RadioRow
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner

@Composable
fun ScheduleExceptionRoute(key: ScheduleExceptionKey) {
    val viewModel = hiltViewModel<ScheduleExceptionViewModel, ScheduleExceptionViewModel.Factory>(creationCallback = { it.create(key) })
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    ScheduleExceptionScreen(
        state = state,
        effects = viewModel.effects,
        actions = ExceptionActions(
            onClose = { navigator.goBack() },
            onDone = { navigator.goBack() },
            onRetry = viewModel::load,
            onDateFrom = viewModel::setDateFrom,
            onDateTo = viewModel::setDateTo,
            onMode = viewModel::setMode,
            onAddRow = viewModel::addRow,
            onRemoveRow = viewModel::removeRow,
            onStart = viewModel::setStart,
            onEnd = viewModel::setEnd,
            onNote = viewModel::setNote,
            onSave = viewModel::save,
            onDelete = viewModel::delete,
        ),
    )
}

/** Callbacks of the exception editor. */
class ExceptionActions(
    val onClose: () -> Unit = {},
    val onDone: () -> Unit = {},
    val onRetry: () -> Unit = {},
    val onDateFrom: (LocalDate) -> Unit = {},
    val onDateTo: (LocalDate) -> Unit = {},
    val onMode: (ExceptionMode) -> Unit = {},
    val onAddRow: (IntervalKind) -> Unit = {},
    val onRemoveRow: (Int) -> Unit = {},
    val onStart: (Int, DayMinute) -> Unit = { _, _ -> },
    val onEnd: (Int, DayMinute) -> Unit = { _, _ -> },
    val onNote: (String) -> Unit = {},
    val onSave: () -> Unit = {},
    val onDelete: () -> Unit = {},
)

/**
 * A schedule exception (architecture 10.4): dates, what changes (a day off, other hours, extra time, a busy time),
 * the hours when the mode needs them, a note; «Зберегти» at the bottom and «Видалити» for an existing one.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ScheduleExceptionScreen(
    state: ScheduleExceptionUiState,
    effects: Flow<ScheduleExceptionEffect> = emptyFlow(),
    actions: ExceptionActions = ExceptionActions(),
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val spacing = NailsTheme.spacing
    var confirmDelete by rememberSaveable { mutableStateOf(false) }
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                ScheduleExceptionEffect.Done -> actions.onDone()
                is ScheduleExceptionEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
                is ScheduleExceptionEffect.ShowText -> snackbars.showSnackbar(effect.text)
            }
        }
    }
    val busy = state.isSaving || state.isDeleting
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = actions.onClose) { Icon(Icons.Filled.Close, contentDescription = stringResource(R.string.form_close)) }
                },
                title = { Text(stringResource(if (state.isNew) R.string.exception_new_title else R.string.exception_edit_title)) },
                actions = {
                    if (state.base != null) {
                        IconButton(
                            onClick = { confirmDelete = true },
                            enabled = network.canEdit && !busy,
                            modifier = Modifier.testTag(TAG_EXCEPTION_DELETE),
                        ) {
                            if (state.isDeleting) ButtonProgress() else Icon(Icons.Filled.Delete, contentDescription = stringResource(R.string.action_delete))
                        }
                    }
                },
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
                        .testTag(TAG_EXCEPTION_SAVE),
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
            val to = state.dateTo
            when {
                state.loadError != null -> StateMessage(
                    text = if (state.loadError == UserError.NotFound) stringResource(R.string.exception_not_found) else state.loadError.text(),
                    actionLabel = stringResource(R.string.retry),
                    onAction = actions.onRetry,
                )
                state.isLoading || today == null || from == null || to == null ->
                    Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                else -> Column(
                    modifier = Modifier
                        .fillMaxSize()
                        .verticalScroll(rememberScrollState())
                        .padding(spacing.medium)
                        .widthIn(max = spacing.formMaxWidth)
                        .testTag(TAG_EXCEPTION_FORM),
                    verticalArrangement = Arrangement.spacedBy(spacing.small),
                ) {
                    // An exception already in progress keeps its start; a new date is from today on.
                    DateField(stringResource(R.string.exception_date_from), from, today, enabled = !busy, onPick = actions.onDateFrom)
                    state.fieldErrors[ExceptionField.DateFrom]?.let { ErrorText(it) }
                    DateField(
                        stringResource(R.string.exception_date_to),
                        to,
                        today,
                        enabled = !busy,
                        onPick = actions.onDateTo,
                        notBefore = maxOf(from, today),
                    )
                    state.fieldErrors[ExceptionField.DateTo]?.let { ErrorText(it) }
                    FormSectionTitle(stringResource(R.string.exception_what))
                    Column(Modifier.selectableGroup()) {
                        ExceptionMode.entries.forEach { mode ->
                            RadioRow(
                                title = stringResource(mode.labelRes()),
                                subtitle = stringResource(mode.hintRes()),
                                selected = state.mode == mode,
                                onSelect = { actions.onMode(mode) },
                                enabled = !busy,
                                modifier = Modifier.testTag(TAG_MODE_PREFIX + mode.name),
                            )
                        }
                    }
                    state.fieldErrors[ExceptionField.Mode]?.let { ErrorText(it) }
                    if (state.mode.allowsIntervals) {
                        FormSectionTitle(stringResource(R.string.exception_hours))
                        state.visibleRows.forEach { row ->
                            IntervalRowEditor(
                                row = row,
                                error = state.rowErrors[row.key],
                                enabled = !busy,
                                onStart = { actions.onStart(row.key, it) },
                                onEnd = { actions.onEnd(row.key, it) },
                                onRemove = { actions.onRemoveRow(row.key) },
                            )
                        }
                        state.intervalsErrors.forEach { ErrorText(it) }
                        Row(horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
                            if (state.mode.onlyKind != IntervalKind.Break) {
                                TextButton(onClick = { actions.onAddRow(IntervalKind.Work) }, enabled = !busy) {
                                    Icon(Icons.Filled.Add, contentDescription = null)
                                    Text(stringResource(R.string.template_add_work))
                                }
                            }
                            if (state.mode.onlyKind != IntervalKind.Work) {
                                TextButton(
                                    onClick = { actions.onAddRow(IntervalKind.Break) },
                                    enabled = !busy,
                                    modifier = Modifier.testTag(TAG_EXCEPTION_ADD_BREAK),
                                ) {
                                    Icon(Icons.Filled.Add, contentDescription = null)
                                    Text(stringResource(R.string.template_add_break))
                                }
                            }
                        }
                    }
                    OutlinedTextField(
                        value = state.note,
                        onValueChange = { if (it.length <= ScheduleExceptionUiState.NOTE_MAX_LENGTH) actions.onNote(it) },
                        label = { Text(stringResource(R.string.exception_note)) },
                        isError = state.fieldErrors[ExceptionField.Note] != null,
                        supportingText = { Text(state.fieldErrors[ExceptionField.Note] ?: stringResource(R.string.exception_note_hint)) },
                        singleLine = true,
                        enabled = !busy,
                        modifier = Modifier
                            .fillMaxWidth()
                            .testTag(TAG_EXCEPTION_NOTE),
                    )
                    FormHint(stringResource(R.string.schedule_exceptions_hint))
                }
            }
        }
    }
    if (confirmDelete) {
        AlertDialog(
            onDismissRequest = { confirmDelete = false },
            title = { Text(stringResource(R.string.exception_delete_title)) },
            text = { Text(stringResource(R.string.exception_delete_text)) },
            confirmButton = {
                TextButton(
                    onClick = {
                        confirmDelete = false
                        actions.onDelete()
                    },
                    enabled = network.canEdit,
                    modifier = Modifier.testTag(TAG_EXCEPTION_DELETE_CONFIRM),
                ) { Text(stringResource(R.string.action_delete)) }
            },
            dismissButton = { TextButton(onClick = { confirmDelete = false }) { Text(stringResource(R.string.action_cancel)) } },
        )
    }
}

internal const val TAG_EXCEPTION_FORM = "exception_form"
internal const val TAG_EXCEPTION_SAVE = "exception_save"
internal const val TAG_EXCEPTION_DELETE = "exception_delete"
internal const val TAG_EXCEPTION_DELETE_CONFIRM = "exception_delete_confirm"
internal const val TAG_EXCEPTION_NOTE = "exception_note"
internal const val TAG_EXCEPTION_ADD_BREAK = "exception_add_break"
internal const val TAG_MODE_PREFIX = "exception_mode_"
