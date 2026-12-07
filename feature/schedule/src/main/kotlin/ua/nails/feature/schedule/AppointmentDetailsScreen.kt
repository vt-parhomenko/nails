package ua.nails.feature.schedule

import android.content.ActivityNotFoundException
import android.content.Intent
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.filled.Call
import androidx.compose.material.icons.filled.DateRange
import androidx.compose.material.icons.filled.Edit
import androidx.compose.material.icons.filled.Info
import androidx.compose.material.icons.filled.Person
import androidx.compose.material.icons.filled.Warning
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.ListItem
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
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
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.KeyboardType
import androidx.core.net.toUri
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.Duration
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.AgentContext
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.CalendarAppointment
import ua.nails.core.model.CancelReason
import ua.nails.core.model.Money
import ua.nails.core.model.UaPhone
import ua.nails.core.ui.agent.ReportAgentContext
import ua.nails.core.ui.appointment.labelRes
import ua.nails.core.ui.appointment.referralLabelRes
import ua.nails.core.ui.appointment.fullLabelRes
import ua.nails.core.ui.appointment.labelColor
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.text
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.format.durationText
import ua.nails.core.ui.format.parseHryvnias
import ua.nails.core.ui.format.text
import ua.nails.core.ui.navigation.AppointmentFormKey
import ua.nails.core.ui.navigation.ClientKey
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner
import ua.nails.core.ui.tenant.LocalTenantUi

@Composable
fun AppointmentDetailsRoute(appointmentId: String) {
    val viewModel = hiltViewModel<AppointmentDetailsViewModel, AppointmentDetailsViewModel.Factory>(
        creationCallback = { it.create(appointmentId) },
    )
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { viewModel.onHidden() }
    }
    // «Перенеси цей запис на завтра» (plan 1.6.1): the assistant knows which appointment is open.
    ReportAgentContext(AgentContext(screen = AgentContext.SCREEN_APPOINTMENT, appointmentId = appointmentId))
    AppointmentDetailsScreen(
        state = state,
        effects = viewModel.effects,
        onBack = { navigator.goBack() },
        onRetry = viewModel::reload,
        onAction = viewModel::perform,
        onReschedule = { navigator.navigate(AppointmentFormKey(appointmentId = appointmentId)) },
        onOpenClient = { navigator.navigate(ClientKey(it)) },
        onSaveNote = viewModel::saveNote,
        onSaveFinalPrice = viewModel::saveFinalPrice,
    )
}

/** Which confirmation dialog is open. */
private enum class DetailsDialog { Decline, Cancel, Complete, NoShow, Note, FinalPrice }

/**
 * Appointment details (architecture 10.4): client with a call button, time, services and prices, status, source,
 * the client's comment and the master's note; actions of the current status. Offline the actions are disabled and,
 * if the details were never loaded, the cached block of the day is shown.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun AppointmentDetailsScreen(
    state: AppointmentDetailsUiState,
    effects: Flow<DetailsEffect> = emptyFlow(),
    onBack: () -> Unit = {},
    onRetry: () -> Unit = {},
    onAction: (AppointmentAction) -> Unit = {},
    onReschedule: () -> Unit = {},
    onOpenClient: (String) -> Unit = {},
    onSaveNote: (String?) -> Unit = {},
    onSaveFinalPrice: (Long) -> Unit = {},
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    var dialog by rememberSaveable { mutableStateOf<DetailsDialog?>(null) }
    LaunchedEffect(effects) {
        effects.collect { effect ->
            val text = when (effect) {
                is DetailsEffect.ShowError -> resources.getString(effect.error.message)
                is DetailsEffect.ShowMessage -> resources.getString(effect.message)
                is DetailsEffect.ShowText -> effect.text
            }
            snackbars.showSnackbar(text)
        }
    }
    val zone = state.zone
    val today = state.today
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = onBack) {
                        Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.back))
                    }
                },
                title = { Text(stringResource(R.string.details_title)) },
            )
        },
        bottomBar = {
            if (state.actions.isNotEmpty()) {
                DetailsActions(
                    actions = state.actions,
                    // Changes need the loaded appointment (its version) and the server (architecture 10.7).
                    enabled = network.canEdit && state.appointment != null && state.busy == null,
                    busy = state.busy == DetailsBusy.Action,
                    onAction = { action ->
                        when (action) {
                            DetailsAction.Confirm -> onAction(AppointmentAction.Confirm(notifyClient = true))
                            DetailsAction.Decline -> dialog = DetailsDialog.Decline
                            DetailsAction.Complete -> dialog = DetailsDialog.Complete
                            DetailsAction.NoShow -> dialog = DetailsDialog.NoShow
                            DetailsAction.Reschedule -> onReschedule()
                            DetailsAction.Cancel -> dialog = DetailsDialog.Cancel
                            DetailsAction.EditFinalPrice -> dialog = DetailsDialog.FinalPrice
                        }
                    },
                )
            }
        },
        snackbarHost = { SnackbarHost(snackbars) },
    ) { padding ->
        Column(
            Modifier
                .padding(padding)
                .fillMaxSize(),
        ) {
            if (!network.isOnline) OfflineBanner(updatedAt = null, zone = zone ?: ZoneId.systemDefault(), today = today ?: LocalDate.now())
            val appointment = state.appointment
            val cached = state.cached
            when {
                appointment != null && zone != null && today != null -> DetailsContent(
                    appointment = appointment,
                    zone = zone,
                    today = today,
                    canEdit = network.canEdit && state.busy == null,
                    noteBusy = state.busy == DetailsBusy.Note,
                    onEditNote = { dialog = DetailsDialog.Note },
                    onOpenClient = onOpenClient,
                )
                state.isLoading && cached == null -> Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) {
                    CircularProgressIndicator()
                }
                cached != null && zone != null && today != null && state.loadError != UserError.NotFound -> CachedContent(cached, zone, today)
                state.loadError != null -> StateMessage(
                    text = state.loadError.text(),
                    actionLabel = stringResource(R.string.today_retry),
                    onAction = onRetry,
                )
            }
        }
    }

    val appointment = state.appointment
    when (dialog) {
        DetailsDialog.Decline -> ConfirmWithNotifyDialog(
            title = stringResource(R.string.details_decline_title),
            confirmLabel = stringResource(R.string.action_decline),
            enabled = network.canEdit,
            onConfirm = { notify -> onAction(AppointmentAction.Decline(notify)) },
            onDismiss = { dialog = null },
        )
        DetailsDialog.Cancel -> CancelDialog(
            enabled = network.canEdit,
            onConfirm = { reason, notify -> onAction(AppointmentAction.Cancel(reason, notify)) },
            onDismiss = { dialog = null },
        )
        DetailsDialog.Complete -> AmountDialog(
            title = stringResource(R.string.details_complete_title),
            text = stringResource(R.string.details_complete_text),
            initial = appointment?.totalPrice,
            confirmLabel = stringResource(R.string.action_complete),
            enabled = network.canEdit,
            onConfirm = { onAction(AppointmentAction.Complete(it)) },
            onDismiss = { dialog = null },
        )
        DetailsDialog.NoShow -> AlertDialog(
            onDismissRequest = { dialog = null },
            title = { Text(stringResource(R.string.details_no_show_title)) },
            text = { Text(stringResource(R.string.details_no_show_text)) },
            confirmButton = {
                TextButton(
                    enabled = network.canEdit,
                    onClick = {
                        dialog = null
                        onAction(AppointmentAction.NoShow)
                    },
                    modifier = Modifier.testTag(TAG_DIALOG_CONFIRM),
                ) { Text(stringResource(R.string.action_no_show)) }
            },
            dismissButton = { TextButton(onClick = { dialog = null }) { Text(stringResource(R.string.dialog_back)) } },
        )
        DetailsDialog.Note -> NoteDialog(
            initial = appointment?.staffNote.orEmpty(),
            enabled = network.canEdit,
            onSave = onSaveNote,
            onDismiss = { dialog = null },
        )
        DetailsDialog.FinalPrice -> AmountDialog(
            title = stringResource(R.string.details_final_price_title),
            text = null,
            initial = appointment?.finalPrice ?: appointment?.totalPrice,
            confirmLabel = stringResource(R.string.action_save),
            enabled = network.canEdit,
            onConfirm = { amount -> amount?.let(onSaveFinalPrice) },
            onDismiss = { dialog = null },
        )
        null -> Unit
    }
}

@Composable
private fun DetailsContent(
    appointment: Appointment,
    zone: ZoneId,
    today: LocalDate,
    canEdit: Boolean,
    noteBusy: Boolean,
    onEditNote: () -> Unit,
    onOpenClient: (String) -> Unit,
) {
    val tenantUi = LocalTenantUi.current
    val context = LocalContext.current
    val start = appointment.startsAt.atZoneSameInstant(zone)
    val minutes = appointment.totalDurationMin ?: Duration.between(appointment.startsAt, appointment.endsAt).toMinutes().toInt()
    LazyColumn(Modifier.fillMaxSize().testTag(TAG_DETAILS)) {
        item(key = "client") {
            val phone = appointment.clientPhone
            val clientId = appointment.clientId
            ListItem(
                leadingContent = { Icon(Icons.Filled.Person, contentDescription = null) },
                overlineContent = { Text(stringResource(R.string.details_client)) },
                supportingContent = phone?.let { { Text(UaPhone.display(it)) } },
                trailingContent = phone?.let {
                    {
                        IconButton(onClick = {
                            try {
                                context.startActivity(Intent(Intent.ACTION_DIAL, "tel:$it".toUri()))
                            } catch (_: ActivityNotFoundException) {
                                // No dialer (tablet): nothing to open.
                            }
                        }) { Icon(Icons.Filled.Call, contentDescription = stringResource(R.string.details_call)) }
                    }
                },
                // The client card (plan 1.4.3): history, notes, blacklist, «Записати».
                modifier = Modifier
                    .clickable(enabled = clientId != null, onClickLabel = stringResource(R.string.details_open_client)) {
                        clientId?.let(onOpenClient)
                    }
                    .testTag(TAG_DETAILS_CLIENT),
            ) {
                Text(appointment.clientName ?: stringResource(R.string.today_client_unknown), style = MaterialTheme.typography.titleLarge)
            }
        }
        item(key = "time") {
            ListItem(
                leadingContent = { Icon(Icons.Filled.DateRange, contentDescription = null) },
                supportingContent = {
                    Text(
                        stringResource(
                            R.string.details_time,
                            UkFormats.time(appointment.startsAt, zone),
                            UkFormats.time(appointment.endsAt, zone),
                            durationText(minutes),
                        ),
                    )
                },
            ) { Text(UkFormats.weekdayDayMonth(start.toLocalDate(), today)) }
        }
        if (tenantUi.showsStudioControls) {
            appointment.staffId?.let { tenantUi.staffName(it) }?.let { master ->
                item(key = "master") {
                    ListItem(
                        overlineContent = { Text(stringResource(R.string.details_master)) },
                        leadingContent = { Icon(Icons.Filled.Person, contentDescription = null) },
                    ) { Text(master) }
                }
            }
        }
        item(key = "status") { StatusItem(appointment, zone, today) }
        if (appointment.outsideHours) {
            item(key = "outside") {
                ListItem(leadingContent = { Icon(Icons.Filled.Warning, contentDescription = null) }) {
                    Text(stringResource(R.string.details_outside_hours))
                }
            }
        }
        item(key = "services-divider") { HorizontalDivider() }
        items(appointment.items, key = { "item:" + it.serviceId + it.name }) { item ->
            ListItem(
                supportingContent = item.durationMin?.let { { Text(durationText(it)) } },
                trailingContent = item.price?.let { { Text(it.text()) } },
            ) { Text(item.name) }
        }
        appointment.totalPrice?.let { total ->
            item(key = "total") {
                ListItem(trailingContent = { Text(total.text(), style = MaterialTheme.typography.titleMedium) }) {
                    Text(stringResource(R.string.details_total), style = MaterialTheme.typography.titleMedium)
                }
            }
        }
        appointment.finalPrice?.let { paid ->
            item(key = "paid") {
                ListItem(trailingContent = { Text(paid.text(), style = MaterialTheme.typography.titleMedium) }) {
                    Text(stringResource(R.string.details_final_price))
                }
            }
        }
        item(key = "source-divider") { HorizontalDivider() }
        item(key = "source") {
            val referral = appointment.referralSrc?.let(::referralLabelRes)?.let { stringResource(it) }
            ListItem(
                leadingContent = { Icon(Icons.Filled.Info, contentDescription = null) },
                overlineContent = { Text(stringResource(R.string.details_source)) },
            ) {
                val source = stringResource(appointment.source.labelRes())
                Text(if (referral != null) stringResource(R.string.details_source_with_referral, source, referral) else source)
            }
        }
        appointment.clientComment?.let { comment ->
            item(key = "comment") {
                ListItem(overlineContent = { Text(stringResource(R.string.details_client_comment)) }) { Text(comment) }
            }
        }
        item(key = "note") {
            ListItem(
                leadingContent = { Icon(Icons.Filled.Edit, contentDescription = null) },
                overlineContent = { Text(stringResource(R.string.details_note)) },
                trailingContent = {
                    TextButton(onClick = onEditNote, enabled = canEdit, modifier = Modifier.testTag(TAG_EDIT_NOTE)) {
                        if (noteBusy) {
                            ButtonProgress()
                        } else {
                            Text(stringResource(if (appointment.staffNote == null) R.string.action_add else R.string.action_change))
                        }
                    }
                },
            ) {
                Text(
                    appointment.staffNote ?: stringResource(R.string.details_note_empty),
                    color = if (appointment.staffNote == null) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.onSurface,
                )
            }
        }
    }
}

@Composable
private fun StatusItem(appointment: Appointment, zone: ZoneId, today: LocalDate) {
    val supporting: String? = when {
        appointment.cancelledAt != null -> {
            val at = appointment.cancelledAt!!.atZoneSameInstant(zone)
            val parts = listOfNotNull(
                stringResource(R.string.details_cancelled_at, UkFormats.dayMonth(at.toLocalDate(), today), UkFormats.time(at)),
                appointment.cancelledBy?.let { stringResource(cancelledByLabelRes(it)) },
                appointment.cancelReason?.let(::cancelReasonLabelRes)?.let { stringResource(it) },
            )
            parts.joinToString(" · ")
        }
        appointment.confirmedAt != null -> {
            val at = appointment.confirmedAt!!.atZoneSameInstant(zone)
            stringResource(R.string.details_confirmed_at, UkFormats.dayMonth(at.toLocalDate(), today), UkFormats.time(at))
        }
        else -> null
    }
    ListItem(
        overlineContent = { Text(stringResource(R.string.details_status)) },
        supportingContent = supporting?.let { { Text(it) } },
        modifier = Modifier.testTag(TAG_STATUS),
    ) {
        Text(stringResource(appointment.status.fullLabelRes()), color = appointment.status.labelColor())
    }
}

/** Offline and never loaded: what the day's cache knows, read-only. */
@Composable
private fun CachedContent(block: CalendarAppointment, zone: ZoneId, today: LocalDate) {
    LazyColumn(Modifier.fillMaxSize().testTag(TAG_DETAILS_CACHED)) {
        item {
            ListItem(leadingContent = { Icon(Icons.Filled.Person, contentDescription = null) }) {
                Text(block.clientName ?: stringResource(R.string.today_client_unknown), style = MaterialTheme.typography.titleLarge)
            }
        }
        item {
            ListItem(
                leadingContent = { Icon(Icons.Filled.DateRange, contentDescription = null) },
                supportingContent = { Text("${UkFormats.time(block.startsAt, zone)}–${UkFormats.time(block.endsAt, zone)}") },
            ) { Text(UkFormats.weekdayDayMonth(block.startsAt.atZoneSameInstant(zone).toLocalDate(), today)) }
        }
        item {
            ListItem(overlineContent = { Text(stringResource(R.string.details_status)) }) {
                Text(stringResource(block.status.fullLabelRes()), color = block.status.labelColor())
            }
        }
        if (block.serviceNames.isNotEmpty()) item { ListItem { Text(block.serviceNames.joinToString(", ")) } }
        item {
            Text(
                stringResource(R.string.details_cached_hint),
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.padding(NailsTheme.spacing.medium),
            )
        }
    }
}

/** Buttons of the current status; the first one (confirm / done) is the main action. */
@Composable
private fun DetailsActions(actions: List<DetailsAction>, enabled: Boolean, busy: Boolean, onAction: (DetailsAction) -> Unit) {
    Surface(color = MaterialTheme.colorScheme.surfaceContainer) {
        FlowRow(
            modifier = Modifier
                .fillMaxWidth()
                .padding(NailsTheme.spacing.medium)
                .testTag(TAG_ACTIONS),
            horizontalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small),
            verticalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small),
        ) {
            actions.forEachIndexed { index, action ->
                val label = stringResource(action.labelRes())
                val modifier = Modifier.testTag(TAG_ACTION_PREFIX + action.name)
                if (index == 0 && (action == DetailsAction.Confirm || action == DetailsAction.Complete)) {
                    Button(onClick = { onAction(action) }, enabled = enabled, modifier = modifier) {
                        if (busy) ButtonProgress() else Text(label)
                    }
                } else {
                    OutlinedButton(onClick = { onAction(action) }, enabled = enabled, modifier = modifier) { Text(label) }
                }
            }
        }
    }
}

private fun DetailsAction.labelRes(): Int = when (this) {
    DetailsAction.Confirm -> R.string.action_confirm
    DetailsAction.Decline -> R.string.action_decline
    DetailsAction.Complete -> R.string.action_complete
    DetailsAction.NoShow -> R.string.action_no_show
    DetailsAction.Reschedule -> R.string.action_reschedule
    DetailsAction.Cancel -> R.string.action_cancel
    DetailsAction.EditFinalPrice -> R.string.action_edit_final_price
}

@Composable
private fun ConfirmWithNotifyDialog(
    title: String,
    confirmLabel: String,
    enabled: Boolean,
    onConfirm: (Boolean) -> Unit,
    onDismiss: () -> Unit,
) {
    var notify by rememberSaveable { mutableStateOf(true) }
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(title) },
        text = { NotifyClientRow(notify, onChange = { notify = it }) },
        confirmButton = {
            TextButton(
                enabled = enabled,
                onClick = {
                    onDismiss()
                    onConfirm(notify)
                },
                modifier = Modifier.testTag(TAG_DIALOG_CONFIRM),
            ) { Text(confirmLabel) }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.dialog_back)) } },
    )
}

@Composable
private fun CancelDialog(
    enabled: Boolean,
    onConfirm: (CancelReason, Boolean) -> Unit,
    onDismiss: () -> Unit,
) {
    var reason by rememberSaveable { mutableStateOf(CancelReason.ClientCancelled) }
    var notify by rememberSaveable { mutableStateOf(true) }
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(stringResource(R.string.details_cancel_title)) },
        text = {
            Column {
                CancelReasonPicker(reason, onChange = { reason = it })
                NotifyClientRow(notify, onChange = { notify = it })
            }
        },
        confirmButton = {
            TextButton(
                enabled = enabled,
                onClick = {
                    onDismiss()
                    onConfirm(reason, notify)
                },
                modifier = Modifier.testTag(TAG_DIALOG_CONFIRM),
            ) { Text(stringResource(R.string.action_cancel_appointment)) }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.dialog_back)) } },
    )
}

/** Amount in hryvnias ("650" or "650,50"); null result — the appointment total (complete without a sum). */
@Composable
private fun AmountDialog(
    title: String,
    text: String?,
    initial: Money?,
    confirmLabel: String,
    enabled: Boolean,
    onConfirm: (Long?) -> Unit,
    onDismiss: () -> Unit,
) {
    var value by rememberSaveable { mutableStateOf(initial?.let(UkFormats::amount)?.replace(GROUPING_SPACES, "").orEmpty()) }
    val parsed = parseHryvnias(value)
    val valid = value.isBlank() || parsed != null
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(title) },
        text = {
            Column(verticalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small)) {
                text?.let { Text(it) }
                OutlinedTextField(
                    value = value,
                    onValueChange = { value = it },
                    label = { Text(stringResource(R.string.details_amount_label)) },
                    suffix = { Text(stringResource(R.string.currency_uah)) },
                    isError = !valid,
                    supportingText = if (!valid) {
                        { Text(stringResource(R.string.details_amount_invalid)) }
                    } else {
                        null
                    },
                    singleLine = true,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                    modifier = Modifier.testTag(TAG_AMOUNT),
                )
            }
        },
        confirmButton = {
            TextButton(
                enabled = enabled && valid,
                onClick = {
                    onDismiss()
                    onConfirm(parsed)
                },
                modifier = Modifier.testTag(TAG_DIALOG_CONFIRM),
            ) { Text(confirmLabel) }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.dialog_back)) } },
    )
}

@Composable
private fun NoteDialog(initial: String, enabled: Boolean, onSave: (String?) -> Unit, onDismiss: () -> Unit) {
    var value by rememberSaveable { mutableStateOf(initial) }
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(stringResource(R.string.details_note)) },
        text = {
            OutlinedTextField(
                value = value,
                onValueChange = { if (it.length <= NOTE_MAX_LENGTH) value = it },
                placeholder = { Text(stringResource(R.string.details_note_hint)) },
                minLines = 3,
                modifier = Modifier
                    .fillMaxWidth()
                    .testTag(TAG_NOTE_FIELD),
            )
        },
        confirmButton = {
            TextButton(
                enabled = enabled && value.trim() != initial.trim(),
                onClick = {
                    onDismiss()
                    onSave(value.trim().ifEmpty { null })
                },
                modifier = Modifier.testTag(TAG_DIALOG_CONFIRM),
            ) { Text(stringResource(R.string.action_save)) }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.dialog_back)) } },
    )
}

/** "1 250" from [UkFormats.amount] has grouping spaces that a text field does not need. */
private val GROUPING_SPACES = Regex("[\\s\\u00A0\\u202F]")

/** The server limit of a note (architecture 7.19). */
internal const val NOTE_MAX_LENGTH = 1000

internal const val TAG_DETAILS = "details"
internal const val TAG_DETAILS_CACHED = "details_cached"
internal const val TAG_DETAILS_CLIENT = "details_client"
internal const val TAG_ACTIONS = "details_actions"
internal const val TAG_ACTION_PREFIX = "details_action_"
internal const val TAG_STATUS = "details_status"
internal const val TAG_EDIT_NOTE = "details_edit_note"
internal const val TAG_NOTE_FIELD = "details_note_field"
internal const val TAG_AMOUNT = "details_amount"
internal const val TAG_DIALOG_CONFIRM = "dialog_confirm"
