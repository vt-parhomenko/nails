package ua.nails.feature.agent

import android.Manifest
import android.content.Intent
import android.net.Uri
import android.provider.Settings
import androidx.activity.compose.LocalActivity
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.AlertDialogDefaults
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.rememberModalBottomSheetState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.hapticfeedback.HapticFeedbackType
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.format.DateTimeFormatter
import kotlinx.coroutines.launch
import ua.nails.core.model.AgentContext
import ua.nails.core.model.CardBlock
import ua.nails.core.model.CardSlot
import ua.nails.core.ui.agent.LocalAgentContext
import ua.nails.core.ui.navigation.AppointmentFormKey
import ua.nails.core.ui.network.LocalNetworkStatus

/**
 * The microphone of the bottom bar (architecture 10.3, plan 1.6.1): one touch from any tab — hold and talk, or a tap
 * that opens the assistant. The command takes the context of the open screen ([LocalAgentContext]).
 */
@Composable
fun AgentMicButton(viewModel: AgentViewModel, modifier: Modifier = Modifier) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val label = if (state.unseen) stringResource(R.string.agent_unseen) else state.phase.label()
    MicFab(
        state = state,
        gestures = rememberMicGestures(viewModel),
        modifier = modifier.semantics { if (label != null) stateDescription = label },
    )
}

/**
 * The recording panel over the screens while the microphone of the bar is held (the sheet shows its own): above the
 * bottom bar, so the finger can slide up to lock and left to cancel.
 */
@Composable
fun AgentRecordingOverlay(viewModel: AgentViewModel, modifier: Modifier = Modifier) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val recording = state.recording
    if (recording == null || state.sheetOpen) return
    Surface(
        color = MaterialTheme.colorScheme.surfaceContainerHigh,
        shape = MaterialTheme.shapes.large,
        tonalElevation = AlertDialogDefaults.TonalElevation,
        shadowElevation = AlertDialogDefaults.TonalElevation,
        modifier = modifier
            .testTag(TAG_RECORDING_OVERLAY),
    ) {
        RecordingPanel(
            recording = recording,
            pressMode = state.pressMode,
            onCancel = viewModel::cancelRecording,
            onSend = viewModel::sendRecording,
        )
    }
}

/**
 * «Виконано: … · Відмінити» over the screens when the sheet was closed within 10 s of a plan's execution (plan 1.6.3):
 * the sheet shows its own.
 */
@Composable
fun AgentUndoOverlay(viewModel: AgentViewModel, modifier: Modifier = Modifier) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val offer = state.undoOffer
    if (offer == null || state.sheetOpen) return
    UndoSnackbar(offer, onUndo = viewModel::undoFromSnackbar, modifier = modifier)
}

/**
 * The assistant sheet over any screen (architecture 10.3), the microphone permission with its explanation, the
 * vibration of a recording; a recording stops when the app leaves the foreground. [onBook] opens a new appointment at a
 * free time tapped in an answer card (the navigation belongs to `:app`).
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun AgentLayer(viewModel: AgentViewModel, onBook: (AppointmentFormKey) -> Unit = {}) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val haptics = LocalHapticFeedback.current
    var dialog by rememberSaveable { mutableStateOf<PermissionDialog?>(null) }
    val activity = LocalActivity.current
    val permission = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
        // Denied for good («Don't ask again», or twice on Android 11+): only the app settings can turn it on.
        if (!granted && activity?.shouldShowRequestPermissionRationale(Manifest.permission.RECORD_AUDIO) == false) {
            dialog = PermissionDialog.Denied
        }
    }
    LaunchedEffect(viewModel) {
        viewModel.effects.collect { effect ->
            when (effect) {
                AgentEffect.AskMicPermission -> dialog = PermissionDialog.Rationale
                AgentEffect.Vibrate -> haptics.performHapticFeedback(HapticFeedbackType.LongPress)
            }
        }
    }
    LifecycleStartEffect(viewModel) {
        onStopOrDispose { viewModel.onAppHidden() }
    }

    when (dialog) {
        // Without the microphone the assistant still takes typed commands: «Не зараз» opens it with the text field.
        PermissionDialog.Rationale -> AlertDialog(
            onDismissRequest = {
                dialog = null
                viewModel.openSheet()
            },
            title = { Text(stringResource(R.string.agent_permission_title)) },
            text = { Text(stringResource(R.string.agent_permission_text)) },
            confirmButton = {
                TextButton(
                    onClick = {
                        dialog = null
                        permission.launch(Manifest.permission.RECORD_AUDIO)
                    },
                    modifier = Modifier.testTag(TAG_PERMISSION_ALLOW),
                ) { Text(stringResource(R.string.agent_permission_allow)) }
            },
            dismissButton = {
                TextButton(onClick = {
                    dialog = null
                    viewModel.openSheet()
                }) { Text(stringResource(R.string.agent_permission_later)) }
            },
        )
        PermissionDialog.Denied -> {
            val context = LocalContext.current
            AlertDialog(
                onDismissRequest = {
                    dialog = null
                    viewModel.openSheet()
                },
                title = { Text(stringResource(R.string.agent_permission_title)) },
                text = { Text(stringResource(R.string.agent_permission_denied_text)) },
                confirmButton = {
                    TextButton(onClick = {
                        dialog = null
                        context.startActivity(
                            Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", context.packageName, null))
                                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
                        )
                    }) { Text(stringResource(R.string.agent_permission_settings)) }
                },
                dismissButton = {
                    TextButton(onClick = {
                        dialog = null
                        viewModel.openSheet()
                    }) { Text(stringResource(R.string.agent_permission_later)) }
                },
            )
        }
        null -> Unit
    }

    if (state.sheetOpen) {
        val sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = true)
        val scope = rememberCoroutineScope()
        val holder = LocalAgentContext.current
        val mic = rememberMicGestures(viewModel)
        ModalBottomSheet(onDismissRequest = viewModel::closeSheet, sheetState = sheetState) {
            AgentSheetContent(
                state = state,
                isOnline = LocalNetworkStatus.current.isOnline,
                actions = AgentSheetActions(
                    onClose = { scope.launch { sheetState.hide() }.invokeOnCompletion { viewModel.closeSheet() } },
                    onNewConversation = viewModel::newConversation,
                    onDraftChange = viewModel::onDraftChange,
                    onSendDraft = { viewModel.sendDraft(holder?.current ?: AgentContext.None) },
                    onRetry = viewModel::retry,
                    onCancelTurn = viewModel::cancelTurn,
                    onOption = { viewModel.sendText(it, holder?.current ?: AgentContext.None) },
                    onCancelRecording = viewModel::cancelRecording,
                    onSendRecording = viewModel::sendRecording,
                    mic = mic,
                    onEditPlan = viewModel::editPlan,
                    onConfirmPlan = viewModel::confirmPlan,
                    onRejectPlan = viewModel::rejectPlan,
                    onUndoPlan = viewModel::undoPlan,
                    onBook = { block, slot ->
                        bookingKey(block, slot)?.let { key ->
                            scope.launch { sheetState.hide() }.invokeOnCompletion {
                                viewModel.closeSheet()
                                onBook(key)
                            }
                        }
                    },
                    onUndoSnackbar = viewModel::undoFromSnackbar,
                ),
            )
        }
    }
}

@Composable
private fun rememberMicGestures(viewModel: AgentViewModel): MicGestures {
    val holder = LocalAgentContext.current
    return remember(viewModel, holder) {
        MicGestures(
            onPress = { viewModel.onMicPress(holder?.current ?: AgentContext.None) },
            onLock = viewModel::lockRecording,
            onCancel = viewModel::cancelRecording,
            onRelease = viewModel::onMicRelease,
            onClick = { viewModel.onMicClick(holder?.current ?: AgentContext.None) },
        )
    }
}

/**
 * A free time of an answer card as the new appointment form (architecture 8.5.7, scenario 2): its day, time and master,
 * the service and add-ons the assistant looked for; the master picks the client there. Null — a time it cannot read.
 */
internal fun bookingKey(block: CardBlock.SlotChips, slot: CardSlot): AppointmentFormKey? {
    val start = slot.startsAt ?: return null
    return AppointmentFormKey(
        date = start.toLocalDate().toString(),
        time = start.toLocalTime().format(DateTimeFormatter.ofPattern("HH:mm")),
        staffId = slot.staffId,
        serviceId = block.serviceId,
        addonIds = block.addonIds,
    )
}

private enum class PermissionDialog { Rationale, Denied }

internal const val TAG_RECORDING_OVERLAY = "agent_recording_overlay"
internal const val TAG_PERMISSION_ALLOW = "agent_permission_allow"
