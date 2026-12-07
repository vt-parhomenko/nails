package ua.nails.feature.agent

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Button
import androidx.compose.material3.Icon
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import java.util.Locale
import ua.nails.core.designsystem.icon.NailsIcons
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.MicPressMode

/** Seconds left that the panel starts counting down (the recording stops by itself at 60 s). */
private const val COUNTDOWN_FROM_MS = 10_000L

/**
 * A recording in progress (architecture 10.5): the timer, the sound level, what the finger can do — or, once the
 * recording goes on without holding, «Скасувати» and «Надіслати».
 */
@Composable
internal fun RecordingPanel(
    recording: RecordingState,
    pressMode: MicPressMode,
    onCancel: () -> Unit,
    onSend: () -> Unit,
    modifier: Modifier = Modifier,
) {
    val spacing = NailsTheme.spacing
    Column(
        verticalArrangement = Arrangement.spacedBy(spacing.small),
        modifier = modifier
            .fillMaxWidth()
            .padding(spacing.medium)
            .testTag(TAG_RECORDING),
    ) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
            Icon(NailsIcons.Mic, contentDescription = null, tint = MaterialTheme.colorScheme.error)
            Text(
                text = stringResource(if (recording.locked) R.string.agent_recording_locked else R.string.agent_recording),
                style = MaterialTheme.typography.titleMedium,
            )
            Text(
                text = recording.elapsedMs.clockText(),
                style = MaterialTheme.typography.titleMedium,
                modifier = Modifier.testTag(TAG_RECORDING_TIMER),
            )
        }
        val levelLabel = stringResource(R.string.agent_recording_level)
        LinearProgressIndicator(
            progress = { recording.level },
            modifier = Modifier
                .fillMaxWidth()
                .height(spacing.voiceLevelHeight)
                .semantics { contentDescription = levelLabel },
        )
        if (recording.leftMs <= COUNTDOWN_FROM_MS) {
            Text(
                text = stringResource(R.string.agent_recording_left, ((recording.leftMs + 999) / 1000).toInt()),
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.error,
            )
        }
        if (recording.locked) {
            if (pressMode == MicPressMode.Toggle) {
                Text(
                    text = stringResource(R.string.agent_recording_toggle_hint),
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            Row(horizontalArrangement = Arrangement.spacedBy(spacing.small, Alignment.End), modifier = Modifier.fillMaxWidth()) {
                TextButton(onClick = onCancel, modifier = Modifier.testTag(TAG_RECORDING_CANCEL)) {
                    Text(stringResource(R.string.agent_recording_cancel))
                }
                Button(onClick = onSend, modifier = Modifier.testTag(TAG_RECORDING_SEND)) {
                    Text(stringResource(R.string.agent_recording_send))
                }
            }
        } else {
            Text(
                text = stringResource(R.string.agent_recording_hold_hint),
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
    }
}

/** 0:07, 1:00. */
internal fun Long.clockText(): String {
    val seconds = (this / 1000).coerceAtLeast(0)
    return String.format(Locale.ROOT, "%d:%02d", seconds / 60, seconds % 60)
}

internal const val TAG_RECORDING = "agent_recording"
internal const val TAG_RECORDING_TIMER = "agent_recording_timer"
internal const val TAG_RECORDING_CANCEL = "agent_recording_cancel"
internal const val TAG_RECORDING_SEND = "agent_recording_send"
