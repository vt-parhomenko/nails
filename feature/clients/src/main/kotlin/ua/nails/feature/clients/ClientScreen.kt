package ua.nails.feature.clients

import android.content.ActivityNotFoundException
import android.content.Intent
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.filled.Call
import androidx.compose.material.icons.filled.Close
import androidx.compose.material.icons.filled.Edit
import androidx.compose.material.icons.filled.Info
import androidx.compose.material.icons.filled.Lock
import androidx.compose.material.icons.filled.MoreVert
import androidx.compose.material.icons.filled.Person
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.ListItem
import androidx.compose.material3.ListItemDefaults
import androidx.compose.material3.LocalContentColor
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
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextOverflow
import androidx.core.net.toUri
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
import ua.nails.core.model.AgentContext
import ua.nails.core.model.Appointment
import ua.nails.core.model.Client
import ua.nails.core.model.MergedClient
import ua.nails.core.model.UaPhone
import ua.nails.core.ui.agent.ReportAgentContext
import ua.nails.core.ui.appointment.labelColor
import ua.nails.core.ui.appointment.labelRes
import ua.nails.core.ui.error.text
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.navigation.AppointmentFormKey
import ua.nails.core.ui.navigation.AppointmentKey
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner
import ua.nails.core.ui.tenant.LocalTenantUi

@Composable
fun ClientRoute(clientId: String) {
    val viewModel = hiltViewModel<ClientViewModel, ClientViewModel.Factory>(creationCallback = { it.create(clientId) })
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { viewModel.onHidden() }
    }
    // «Запиши її на п'ятницю» (plan 1.6.1): the assistant knows which client is open.
    ReportAgentContext(AgentContext(screen = AgentContext.SCREEN_CLIENT, clientId = clientId))
    ClientScreen(
        state = state,
        effects = viewModel.effects,
        actions = ClientActions(
            onBack = { navigator.goBack() },
            onRetry = viewModel::reload,
            onBook = { client -> navigator.navigate(AppointmentFormKey(clientId = client.id, clientName = client.displayName)) },
            onEdit = { navigator.navigate(ClientFormKey(clientId = clientId)) },
            onMerge = { navigator.navigate(ClientMergeKey(clientId)) },
            onBlock = viewModel::block,
            onUnblock = viewModel::unblock,
            onRevertMerge = viewModel::revertMerge,
            onForgetMerge = viewModel::forgetMerge,
            onOpenAppointment = { navigator.navigate(AppointmentKey(it)) },
            onLoadMoreHistory = viewModel::loadMoreHistory,
            onRetryHistory = viewModel::retryHistory,
        ),
    )
}

/** Everything the card can do; defaults let tests pass only what they need. */
data class ClientActions(
    val onBack: () -> Unit = {},
    val onRetry: () -> Unit = {},
    val onBook: (Client) -> Unit = {},
    val onEdit: () -> Unit = {},
    val onMerge: () -> Unit = {},
    val onBlock: (String?) -> Unit = {},
    val onUnblock: () -> Unit = {},
    val onRevertMerge: (MergedClient) -> Unit = {},
    val onForgetMerge: (MergedClient) -> Unit = {},
    val onOpenAppointment: (String) -> Unit = {},
    val onLoadMoreHistory: () -> Unit = {},
    val onRetryHistory: () -> Unit = {},
)

/** Which dialog is open. */
private sealed interface ClientDialog {
    data object Block : ClientDialog

    data object Unblock : ClientDialog

    data class Revert(val merge: MergedClient) : ClientDialog
}

/**
 * The client card (architecture 10.4): name and phone with a call button, the blacklist, merges done on this device,
 * visits, notes and the history of appointments; «Записати» is the main action. The owner also gets «У чорний
 * список» and «Об'єднати» in the menu. Offline the last loaded card stays and every change is disabled.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ClientScreen(
    state: ClientUiState,
    effects: Flow<ClientEffect> = emptyFlow(),
    actions: ClientActions = ClientActions(),
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val tenantUi = LocalTenantUi.current
    var dialog by remember { mutableStateOf<ClientDialog?>(null) }
    var menuOpen by rememberSaveable { mutableStateOf(false) }
    LaunchedEffect(effects) {
        effects.collect { effect ->
            val text = when (effect) {
                is ClientEffect.ShowError -> resources.getString(effect.error.message)
                is ClientEffect.ShowMessage -> effect.arg?.let { resources.getString(effect.message, it) } ?: resources.getString(effect.message)
                is ClientEffect.ShowText -> effect.text
            }
            snackbars.showSnackbar(text)
        }
    }
    val client = state.client
    val canEdit = network.canEdit && client != null && state.busy == null
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = actions.onBack) {
                        Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.back))
                    }
                },
                title = { Text(stringResource(R.string.client_title)) },
                actions = {
                    if (client != null) {
                        IconButton(onClick = actions.onEdit, enabled = canEdit, modifier = Modifier.testTag(TAG_CLIENT_EDIT)) {
                            Icon(Icons.Filled.Edit, contentDescription = stringResource(R.string.client_edit))
                        }
                    }
                    // Blacklist and merges touch the whole studio: owner only (architecture 7.20).
                    if (client != null && tenantUi.isOwner) {
                        Box {
                            IconButton(onClick = { menuOpen = true }, modifier = Modifier.testTag(TAG_CLIENT_MENU)) {
                                Icon(Icons.Filled.MoreVert, contentDescription = stringResource(R.string.client_more))
                            }
                            DropdownMenu(expanded = menuOpen, onDismissRequest = { menuOpen = false }) {
                                DropdownMenuItem(
                                    text = { Text(stringResource(R.string.client_merge)) },
                                    enabled = canEdit,
                                    onClick = {
                                        menuOpen = false
                                        actions.onMerge()
                                    },
                                    modifier = Modifier.testTag(TAG_CLIENT_MENU_MERGE),
                                )
                                DropdownMenuItem(
                                    text = { Text(stringResource(if (client.isBlocked) R.string.client_unblock else R.string.client_block)) },
                                    enabled = canEdit,
                                    onClick = {
                                        menuOpen = false
                                        dialog = if (client.isBlocked) ClientDialog.Unblock else ClientDialog.Block
                                    },
                                    modifier = Modifier.testTag(TAG_CLIENT_MENU_BLOCK),
                                )
                            }
                        }
                    }
                },
            )
        },
        bottomBar = {
            if (client != null) {
                Surface(color = MaterialTheme.colorScheme.surfaceContainer) {
                    Button(
                        onClick = { actions.onBook(client) },
                        enabled = network.canEdit,
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(NailsTheme.spacing.medium)
                            .testTag(TAG_CLIENT_BOOK),
                    ) { Text(stringResource(R.string.client_book)) }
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
            if (!network.isOnline) OfflineBanner(updatedAt = null, zone = state.zone ?: ZoneId.systemDefault(), today = state.today ?: LocalDate.now())
            val zone = state.zone
            val today = state.today
            when {
                client != null && zone != null && today != null -> ClientContent(
                    state = state,
                    client = client,
                    zone = zone,
                    today = today,
                    canEdit = canEdit,
                    actions = actions,
                    onUnblock = { dialog = ClientDialog.Unblock },
                    onChangeReason = { dialog = ClientDialog.Block },
                    onRevert = { dialog = ClientDialog.Revert(it) },
                )
                state.isGone -> StateMessage(text = stringResource(R.string.client_gone))
                state.isLoading -> Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                state.loadError != null -> StateMessage(
                    text = state.loadError.text(),
                    actionLabel = stringResource(R.string.clients_retry),
                    onAction = actions.onRetry,
                )
            }
        }
    }

    when (val open = dialog) {
        ClientDialog.Block -> BlockDialog(
            initialReason = client?.blockedReason.orEmpty(),
            isChange = client?.isBlocked == true,
            enabled = network.canEdit,
            onConfirm = actions.onBlock,
            onDismiss = { dialog = null },
        )
        ClientDialog.Unblock -> ConfirmDialog(
            title = stringResource(R.string.client_unblock_title),
            text = stringResource(R.string.client_unblock_text),
            confirmLabel = stringResource(R.string.client_unblock_confirm),
            enabled = network.canEdit,
            onConfirm = actions.onUnblock,
            onDismiss = { dialog = null },
        )
        is ClientDialog.Revert -> ConfirmDialog(
            title = stringResource(R.string.client_revert_title, open.merge.fromName),
            text = stringResource(R.string.client_revert_text, open.merge.fromName),
            confirmLabel = stringResource(R.string.client_revert_confirm),
            enabled = network.canEdit,
            onConfirm = { actions.onRevertMerge(open.merge) },
            onDismiss = { dialog = null },
        )
        null -> Unit
    }
}

@Composable
private fun ClientContent(
    state: ClientUiState,
    client: Client,
    zone: ZoneId,
    today: LocalDate,
    canEdit: Boolean,
    actions: ClientActions,
    onUnblock: () -> Unit,
    onChangeReason: () -> Unit,
    onRevert: (MergedClient) -> Unit,
) {
    val tenantUi = LocalTenantUi.current
    val context = LocalContext.current
    LazyColumn(
        Modifier
            .fillMaxSize()
            .testTag(TAG_CLIENT_CARD),
    ) {
        item(key = "name") {
            val phone = client.phone
            ListItem(
                leadingContent = { Icon(Icons.Filled.Person, contentDescription = null) },
                supportingContent = { Text(phone?.let(UaPhone::display) ?: stringResource(R.string.client_no_phone)) },
                trailingContent = phone?.let {
                    {
                        IconButton(onClick = {
                            try {
                                context.startActivity(Intent(Intent.ACTION_DIAL, "tel:$it".toUri()))
                            } catch (_: ActivityNotFoundException) {
                                // No dialer (tablet): nothing to open.
                            }
                        }) { Icon(Icons.Filled.Call, contentDescription = stringResource(R.string.client_call)) }
                    }
                },
            ) {
                Text(client.displayName.ifBlank { stringResource(R.string.client_unnamed) }, style = MaterialTheme.typography.titleLarge)
            }
        }
        if (client.isBlocked) {
            item(key = "blocked") { BlockedBlock(client, today, zone, canEdit && tenantUi.isOwner, onUnblock, onChangeReason) }
        }
        if (tenantUi.isOwner) {
            items(state.merges, key = { "merge:" + it.mergeId }) { merge ->
                MergeRow(merge, zone, today, canEdit, busy = state.busy == ClientBusy.Revert, onRevert, actions.onForgetMerge)
            }
        }
        item(key = "visits") {
            ListItem(
                overlineContent = { Text(stringResource(R.string.client_visits)) },
                supportingContent = client.lastVisitAt?.let { last ->
                    { Text(stringResource(R.string.client_last_visit, UkFormats.dayMonth(last.atZoneSameInstant(zone).toLocalDate(), today))) }
                },
                modifier = Modifier.testTag(TAG_CLIENT_VISITS),
            ) {
                Text(stringResource(R.string.client_visit_counts, client.visitsCount, client.completedVisitsCount, client.noShowCount))
            }
        }
        firstChannelLabel(client.firstChannel)?.let { label ->
            item(key = "source") {
                ListItem(
                    leadingContent = { Icon(Icons.Filled.Info, contentDescription = null) },
                    overlineContent = { Text(stringResource(R.string.client_first_channel)) },
                ) { Text(stringResource(label)) }
            }
        }
        item(key = "notes") {
            ListItem(
                leadingContent = { Icon(Icons.Filled.Edit, contentDescription = null) },
                overlineContent = { Text(stringResource(R.string.client_notes)) },
                trailingContent = {
                    TextButton(onClick = actions.onEdit, enabled = canEdit, modifier = Modifier.testTag(TAG_CLIENT_EDIT_NOTES)) {
                        Text(stringResource(if (client.notes == null) R.string.action_add else R.string.action_change))
                    }
                },
            ) {
                Text(
                    client.notes ?: stringResource(R.string.client_notes_empty),
                    color = if (client.notes == null) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.onSurface,
                )
            }
        }
        item(key = "history-divider") { HorizontalDivider() }
        item(key = "history-title") {
            Text(
                stringResource(R.string.client_history),
                style = MaterialTheme.typography.titleSmall,
                color = MaterialTheme.colorScheme.primary,
                modifier = Modifier.padding(
                    start = NailsTheme.spacing.medium,
                    end = NailsTheme.spacing.medium,
                    top = NailsTheme.spacing.medium,
                ),
            )
        }
        items(state.history, key = { "appointment:" + it.id }) { appointment ->
            HistoryRow(appointment, zone, today, tenantUi.showsStudioControls, actions.onOpenAppointment)
        }
        item(key = "history-footer") {
            Box(
                Modifier
                    .fillMaxWidth()
                    .padding(NailsTheme.spacing.medium),
                contentAlignment = Alignment.Center,
            ) {
                when {
                    state.historyLoading -> CircularProgressIndicator()
                    state.historyError != null -> StateMessage(
                        text = state.historyError.text(),
                        actionLabel = stringResource(R.string.clients_retry),
                        onAction = actions.onRetryHistory,
                    )
                    state.historyLoaded && state.history.isEmpty() -> Text(
                        stringResource(R.string.client_history_empty),
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                    state.historyCursor != null -> OutlinedButton(
                        onClick = actions.onLoadMoreHistory,
                        modifier = Modifier.testTag(TAG_CLIENT_HISTORY_MORE),
                    ) { Text(stringResource(R.string.action_show_more)) }
                }
            }
        }
    }
}

/** «У чорному списку з 5 грудня · причина» and what it means, with the owner's buttons. */
@Composable
private fun BlockedBlock(
    client: Client,
    today: LocalDate,
    zone: ZoneId,
    canChange: Boolean,
    onUnblock: () -> Unit,
    onChangeReason: () -> Unit,
) {
    Surface(
        color = MaterialTheme.colorScheme.errorContainer,
        contentColor = MaterialTheme.colorScheme.onErrorContainer,
        modifier = Modifier
            .fillMaxWidth()
            .testTag(TAG_CLIENT_BLOCKED),
    ) {
        Column(Modifier.padding(bottom = NailsTheme.spacing.small)) {
            // The whole block reads in the error container's content color, not the list's muted one.
            val content = LocalContentColor.current
            ListItem(
                colors = ListItemDefaults.colors(
                    containerColor = Color.Transparent,
                    headlineColor = content,
                    leadingIconColor = content,
                    supportingColor = content,
                ),
                leadingContent = { Icon(Icons.Filled.Lock, contentDescription = null) },
                supportingContent = {
                    Column {
                        val since = client.blockedAt?.let {
                            stringResource(R.string.client_blocked_since, UkFormats.dayMonth(it.atZoneSameInstant(zone).toLocalDate(), today))
                        }
                        val reason = client.blockedReason?.let { stringResource(R.string.client_blocked_reason, it) }
                        listOfNotNull(since, reason).takeIf { it.isNotEmpty() }?.let { Text(it.joinToString(" · ")) }
                        Text(stringResource(R.string.client_blocked_hint))
                    }
                },
            ) { Text(stringResource(R.string.clients_blocked_label), style = MaterialTheme.typography.titleMedium) }
            FlowRow(
                modifier = Modifier.padding(horizontal = NailsTheme.spacing.medium),
                horizontalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small),
            ) {
                OutlinedButton(onClick = onUnblock, enabled = canChange, modifier = Modifier.testTag(TAG_CLIENT_UNBLOCK)) {
                    Text(stringResource(R.string.client_unblock_short))
                }
                TextButton(onClick = onChangeReason, enabled = canChange) { Text(stringResource(R.string.client_change_reason)) }
            }
        }
    }
}

/** «Об'єднано з «Лена»» with «Роз'єднати» (owner only) and a way to hide the row on this device. */
@Composable
private fun MergeRow(
    merge: MergedClient,
    zone: ZoneId,
    today: LocalDate,
    canEdit: Boolean,
    busy: Boolean,
    onRevert: (MergedClient) -> Unit,
    onForget: (MergedClient) -> Unit,
) {
    val date = UkFormats.dayMonth(merge.mergedAt.atZone(zone).toLocalDate(), today)
    ListItem(
        overlineContent = { Text(stringResource(R.string.client_merged_overline)) },
        supportingContent = { Text(listOfNotNull(merge.fromPhone?.let(UaPhone::display), date).joinToString(" · ")) },
        trailingContent = {
            Row(verticalAlignment = Alignment.CenterVertically) {
                TextButton(onClick = { onRevert(merge) }, enabled = canEdit, modifier = Modifier.testTag(TAG_CLIENT_REVERT_PREFIX + merge.mergeId)) {
                    if (busy) ButtonProgress() else Text(stringResource(R.string.client_revert))
                }
                IconButton(onClick = { onForget(merge) }) {
                    Icon(Icons.Filled.Close, contentDescription = stringResource(R.string.client_merge_hide))
                }
            }
        },
    ) { Text(stringResource(R.string.client_merged_with, merge.fromName), maxLines = 1, overflow = TextOverflow.Ellipsis) }
}

@Composable
private fun HistoryRow(appointment: Appointment, zone: ZoneId, today: LocalDate, showMaster: Boolean, onOpen: (String) -> Unit) {
    val tenantUi = LocalTenantUi.current
    val start = appointment.startsAt.atZoneSameInstant(zone)
    val master = if (showMaster) appointment.staffId?.let { tenantUi.staffName(it) } else null
    ListItem(
        overlineContent = { Text(listOfNotNull(UkFormats.weekdayDayMonth(start.toLocalDate(), today), master).joinToString(" · ")) },
        supportingContent = appointment.status.labelRes()?.let {
            { Text(stringResource(it), style = MaterialTheme.typography.labelLarge, color = appointment.status.labelColor()) }
        },
        leadingContent = { Text(UkFormats.time(start), style = MaterialTheme.typography.titleMedium) },
        modifier = Modifier
            .clickable { onOpen(appointment.id) }
            .testTag(TAG_CLIENT_HISTORY_ROW_PREFIX + appointment.id),
    ) {
        Text(
            appointment.services.joinToString(", ").ifEmpty { stringResource(R.string.client_history_no_services) },
            maxLines = 2,
            overflow = TextOverflow.Ellipsis,
        )
    }
}

@Composable
private fun BlockDialog(
    initialReason: String,
    isChange: Boolean,
    enabled: Boolean,
    onConfirm: (String?) -> Unit,
    onDismiss: () -> Unit,
) {
    var reason by rememberSaveable { mutableStateOf(initialReason) }
    AlertDialog(
        onDismissRequest = onDismiss,
        icon = { Icon(Icons.Filled.Lock, contentDescription = null) },
        title = { Text(stringResource(if (isChange) R.string.client_block_change_title else R.string.client_block_title)) },
        text = {
            Column(verticalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small)) {
                if (!isChange) Text(stringResource(R.string.client_block_text))
                OutlinedTextField(
                    value = reason,
                    onValueChange = { if (it.length <= REASON_MAX_LENGTH) reason = it },
                    label = { Text(stringResource(R.string.client_block_reason)) },
                    supportingText = { Text(stringResource(R.string.client_block_reason_hint)) },
                    minLines = 2,
                    modifier = Modifier
                        .fillMaxWidth()
                        .testTag(TAG_CLIENT_BLOCK_REASON),
                )
            }
        },
        confirmButton = {
            TextButton(
                enabled = enabled,
                onClick = {
                    onDismiss()
                    onConfirm(reason.trim().ifEmpty { null })
                },
                modifier = Modifier.testTag(TAG_CLIENT_DIALOG_CONFIRM),
            ) { Text(stringResource(if (isChange) R.string.action_save else R.string.client_block_confirm)) }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.dialog_back)) } },
    )
}

@Composable
internal fun ConfirmDialog(
    title: String,
    text: String,
    confirmLabel: String,
    enabled: Boolean,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
) {
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(title) },
        text = { Text(text) },
        confirmButton = {
            TextButton(
                enabled = enabled,
                onClick = {
                    onDismiss()
                    onConfirm()
                },
                modifier = Modifier.testTag(TAG_CLIENT_DIALOG_CONFIRM),
            ) { Text(confirmLabel) }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.dialog_back)) } },
    )
}

/** Where the client came from first (`first_channel`); unknown channels are not shown. */
private fun firstChannelLabel(channel: String?): Int? = when (channel) {
    "web" -> R.string.client_channel_web
    "staff_app" -> R.string.client_channel_staff
    "telegram", "telegram_mini_app", "telegram_chat" -> R.string.client_channel_telegram
    "viber" -> R.string.client_channel_viber
    "instagram" -> R.string.client_channel_instagram
    else -> null
}

/** The server limit of a blacklist reason (architecture 7.20). */
internal const val REASON_MAX_LENGTH = 500

internal const val TAG_CLIENT_CARD = "client_card"
internal const val TAG_CLIENT_EDIT = "client_edit"
internal const val TAG_CLIENT_EDIT_NOTES = "client_edit_notes"
internal const val TAG_CLIENT_MENU = "client_menu"
internal const val TAG_CLIENT_MENU_MERGE = "client_menu_merge"
internal const val TAG_CLIENT_MENU_BLOCK = "client_menu_block"
internal const val TAG_CLIENT_BOOK = "client_book"
internal const val TAG_CLIENT_BLOCKED = "client_blocked"
internal const val TAG_CLIENT_UNBLOCK = "client_unblock"
internal const val TAG_CLIENT_VISITS = "client_visits"
internal const val TAG_CLIENT_BLOCK_REASON = "client_block_reason"
internal const val TAG_CLIENT_DIALOG_CONFIRM = "client_dialog_confirm"
internal const val TAG_CLIENT_REVERT_PREFIX = "client_revert_"
internal const val TAG_CLIENT_HISTORY_ROW_PREFIX = "client_history_"
internal const val TAG_CLIENT_HISTORY_MORE = "client_history_more"
