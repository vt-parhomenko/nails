package ua.nails.feature.agent

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.Send
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.SuggestionChip
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import ua.nails.core.data.agent.AgentExchange
import ua.nails.core.data.agent.AgentRepository
import ua.nails.core.data.agent.AgentUpload
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.AgentCommand
import ua.nails.core.network.ApiError
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode
import ua.nails.core.ui.error.text
import ua.nails.core.ui.error.toUserError

/** What the sheet can do; the screen under it gives the context of a command. */
internal class AgentSheetActions(
    val onClose: () -> Unit = {},
    val onNewConversation: () -> Unit = {},
    val onDraftChange: (String) -> Unit = {},
    val onSendDraft: () -> Unit = {},
    val onRetry: (String) -> Unit = {},
    val onCancelRecording: () -> Unit = {},
    val onSendRecording: () -> Unit = {},
    val mic: MicGestures = MicGestures({}, {}, {}, {}, {}),
)

/**
 * The assistant (architecture 10.3, 10.5): the commands of this conversation and what became of them, a notice about
 * the microphone, and at the bottom the text field with the microphone — or the recording in progress.
 */
@Composable
internal fun AgentSheetContent(
    state: AgentUiState,
    isOnline: Boolean,
    actions: AgentSheetActions,
    modifier: Modifier = Modifier,
) {
    val spacing = NailsTheme.spacing
    val exchanges = state.conversation.exchanges
    val listState = rememberLazyListState()
    LaunchedEffect(exchanges.size, state.phase, state.notice) {
        val count = listState.layoutInfo.totalItemsCount
        if (count > 0) listState.animateScrollToItem(count - 1)
    }
    Column(
        modifier = modifier
            .fillMaxWidth()
            .imePadding()
            .testTag(TAG_SHEET),
    ) {
        Row(
            verticalAlignment = Alignment.CenterVertically,
            modifier = Modifier
                .fillMaxWidth()
                .padding(horizontal = spacing.medium),
        ) {
            Text(stringResource(R.string.agent_title), style = MaterialTheme.typography.titleLarge, modifier = Modifier.weight(1f))
            if (exchanges.isNotEmpty()) {
                TextButton(onClick = actions.onNewConversation, modifier = Modifier.testTag(TAG_NEW_CONVERSATION)) {
                    Text(stringResource(R.string.agent_new_conversation))
                }
            }
            TextButton(onClick = actions.onClose) { Text(stringResource(R.string.agent_close)) }
        }
        LazyColumn(
            state = listState,
            verticalArrangement = Arrangement.spacedBy(spacing.medium),
            modifier = Modifier
                .weight(1f, fill = false)
                .fillMaxWidth()
                .testTag(TAG_CONVERSATION),
            contentPadding = PaddingValues(spacing.medium),
        ) {
            if (exchanges.isEmpty()) {
                item(key = "empty") { EmptyHint(onExample = actions.onDraftChange) }
            }
            items(exchanges, key = { it.clientTurnId }) { exchange ->
                ExchangeView(exchange = exchange, onRetry = { actions.onRetry(exchange.clientTurnId) })
            }
            state.notice?.let { notice ->
                item(key = "notice") { NoticeView(notice) }
            }
        }
        HorizontalDivider()
        val recording = state.recording
        if (recording != null) {
            RecordingPanel(recording, state.pressMode, onCancel = actions.onCancelRecording, onSend = actions.onSendRecording)
        } else {
            InputRow(state = state, isOnline = isOnline, actions = actions)
        }
    }
}

@Composable
private fun EmptyHint(onExample: (String) -> Unit) {
    val spacing = NailsTheme.spacing
    Column(verticalArrangement = Arrangement.spacedBy(spacing.small)) {
        Text(stringResource(R.string.agent_empty), style = MaterialTheme.typography.bodyLarge)
        Text(
            stringResource(R.string.agent_examples),
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        listOf(R.string.agent_example_free, R.string.agent_example_book, R.string.agent_example_week).forEach { example ->
            val text = stringResource(example)
            SuggestionChip(onClick = { onExample(text) }, label = { Text(text) })
        }
    }
}

@Composable
private fun NoticeView(notice: AgentNotice) {
    Text(
        text = stringResource(
            when (notice) {
                AgentNotice.HoldHint -> R.string.agent_hold_hint
                AgentNotice.MicUnavailable -> R.string.agent_mic_unavailable
                AgentNotice.RecordingTooShort -> R.string.agent_recording_too_short
            },
        ),
        style = MaterialTheme.typography.bodyMedium,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
        modifier = Modifier.testTag(TAG_NOTICE),
    )
}

@Composable
private fun InputRow(state: AgentUiState, isOnline: Boolean, actions: AgentSheetActions) {
    val spacing = NailsTheme.spacing
    Column(modifier = Modifier.padding(spacing.medium), verticalArrangement = Arrangement.spacedBy(spacing.small)) {
        if (!isOnline) {
            Text(
                stringResource(R.string.agent_offline),
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
            OutlinedTextField(
                value = state.draft,
                onValueChange = actions.onDraftChange,
                placeholder = { Text(stringResource(R.string.agent_input_placeholder)) },
                enabled = isOnline,
                maxLines = 4,
                keyboardOptions = KeyboardOptions(imeAction = ImeAction.Send),
                keyboardActions = KeyboardActions(onSend = { actions.onSendDraft() }),
                modifier = Modifier
                    .weight(1f)
                    .testTag(TAG_INPUT),
            )
            if (state.draft.isNotBlank()) {
                IconButton(onClick = actions.onSendDraft, enabled = isOnline, modifier = Modifier.testTag(TAG_SEND)) {
                    Icon(Icons.AutoMirrored.Filled.Send, contentDescription = stringResource(R.string.agent_send))
                }
            } else {
                MicIconButton(state = state, gestures = actions.mic, enabled = isOnline)
            }
        }
    }
}

/** One command: what the master said or wrote, then where it is. */
@Composable
private fun ExchangeView(exchange: AgentExchange, onRetry: () -> Unit) {
    val spacing = NailsTheme.spacing
    Column(verticalArrangement = Arrangement.spacedBy(spacing.small), modifier = Modifier.fillMaxWidth()) {
        Surface(
            color = MaterialTheme.colorScheme.secondaryContainer,
            shape = MaterialTheme.shapes.large,
            modifier = Modifier
                .align(Alignment.End)
                .widthIn(max = spacing.formMaxWidth),
        ) {
            Text(
                text = exchange.commandText(),
                style = MaterialTheme.typography.bodyLarge,
                modifier = Modifier.padding(horizontal = spacing.medium, vertical = spacing.small),
            )
        }
        ExchangeStatus(exchange, onRetry)
    }
}

@Composable
private fun AgentExchange.commandText(): String = turn?.transcript?.takeIf(String::isNotBlank) ?: when (val command = command) {
    is AgentCommand.Text -> command.text
    is AgentCommand.Voice -> stringResource(R.string.agent_voice_command, command.audio.durationMs.clockText())
}

@Composable
private fun ExchangeStatus(exchange: AgentExchange, onRetry: () -> Unit) {
    val spacing = NailsTheme.spacing
    when (val upload = exchange.upload) {
        is AgentUpload.Sending -> Progress(
            if (upload.attempt == 1) {
                stringResource(R.string.agent_phase_uploading)
            } else {
                stringResource(R.string.agent_phase_uploading_retry, upload.attempt, AgentRepository.UPLOAD_RETRIES + 1)
            },
        )
        is AgentUpload.Failed -> Column(verticalArrangement = Arrangement.spacedBy(spacing.small)) {
            Text(
                text = uploadErrorText(upload.error),
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.error,
                modifier = Modifier.testTag(TAG_ERROR),
            )
            if (upload.canRetry) {
                if (exchange.command is AgentCommand.Voice) {
                    Text(
                        stringResource(R.string.agent_retry_kept),
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
                OutlinedButton(onClick = onRetry, modifier = Modifier.testTag(TAG_RETRY)) { Text(stringResource(R.string.agent_retry)) }
            }
        }
        AgentUpload.Accepted -> when (exchange.phase()) {
            AgentPhase.Transcribing -> Progress(stringResource(R.string.agent_phase_transcribing))
            AgentPhase.Running -> Progress(stringResource(R.string.agent_phase_running))
            AgentPhase.Idle -> StatusText(stringResource(R.string.agent_phase_cancelled))
            else -> StatusText(exchange.turn?.message ?: stringResource(R.string.agent_phase_done))
        }
    }
}

@Composable
private fun Progress(text: String) {
    val spacing = NailsTheme.spacing
    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
        CircularProgressIndicator(modifier = Modifier.size(spacing.buttonProgressSize), strokeWidth = spacing.buttonProgressStroke)
        Text(text, style = MaterialTheme.typography.bodyMedium, modifier = Modifier.testTag(TAG_STATUS))
    }
}

@Composable
private fun StatusText(text: String) {
    Text(text, style = MaterialTheme.typography.bodyLarge, modifier = Modifier.testTag(TAG_STATUS))
}

/** Why the command did not go, in the master's words; texts of the server where it has its own (402, 429 limit, 422). */
@Composable
internal fun uploadErrorText(error: ApiError): String {
    val problem = error.problem
    return when {
        error is ApiError.Network -> stringResource(R.string.agent_error_network)
        error.problemCode == ProblemCode.CREDITS_EXHAUSTED -> problem?.detail ?: stringResource(R.string.agent_error_credits)
        error.problemCode == ProblemCode.AI_DAILY_LIMIT -> problem?.detail ?: stringResource(R.string.agent_error_daily_limit)
        error is ApiError.RateLimited -> stringResource(R.string.agent_error_too_many)
        problem?.fieldErrors?.containsKey(FIELD_AUDIO) == true ->
            problem.fieldErrors[FIELD_AUDIO]?.firstOrNull() ?: stringResource(R.string.agent_error_audio)
        problem?.fieldErrors?.keys?.any { it.startsWith(FIELD_CONTEXT) } == true -> stringResource(R.string.agent_error_context)
        error is ApiError.Http && error.status >= HTTP_SERVER_ERROR -> stringResource(R.string.agent_error_server)
        error is ApiError.Unexpected -> stringResource(R.string.agent_error_other)
        else -> error.toUserError().text()
    }
}

/** A short word about where the command is, for TalkBack on the microphone; null — nothing going on. */
@Composable
internal fun AgentPhase.label(): String? = when (this) {
    AgentPhase.Idle -> null
    AgentPhase.Recording -> stringResource(R.string.agent_recording)
    AgentPhase.Locked -> stringResource(R.string.agent_recording_locked)
    AgentPhase.Uploading -> stringResource(R.string.agent_phase_uploading)
    AgentPhase.Transcribing -> stringResource(R.string.agent_phase_transcribing)
    AgentPhase.Running -> stringResource(R.string.agent_phase_running)
    AgentPhase.AwaitingConfirmation -> stringResource(R.string.agent_phase_plan)
    AgentPhase.Answered -> stringResource(R.string.agent_phase_done)
    AgentPhase.Error -> stringResource(R.string.agent_phase_error)
}

private const val FIELD_AUDIO = "audio"
private const val FIELD_CONTEXT = "context"
private const val HTTP_SERVER_ERROR = 500

internal const val TAG_SHEET = "agent_sheet"
internal const val TAG_CONVERSATION = "agent_conversation"
internal const val TAG_NEW_CONVERSATION = "agent_new_conversation"
internal const val TAG_INPUT = "agent_input"
internal const val TAG_SEND = "agent_send"
internal const val TAG_NOTICE = "agent_notice"
internal const val TAG_STATUS = "agent_status"
internal const val TAG_ERROR = "agent_error"
internal const val TAG_RETRY = "agent_retry"
