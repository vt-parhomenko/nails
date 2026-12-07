package ua.nails.feature.agent

import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.Send
import androidx.compose.material3.Badge
import androidx.compose.material3.BadgedBox
import androidx.compose.material3.FilledIconButton
import androidx.compose.material3.FloatingActionButton
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.changedToUpIgnoreConsumed
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.positionChangeIgnoreConsumed
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import kotlin.coroutines.cancellation.CancellationException
import ua.nails.core.designsystem.icon.NailsIcons
import ua.nails.core.designsystem.theme.NailsTheme

/** What a finger on the microphone does, in the order it happens. */
internal class MicGestures(
    val onPress: () -> Unit,
    val onLock: () -> Unit,
    val onCancel: () -> Unit,
    val onRelease: () -> Unit,
    /** TalkBack's double tap and switch access: no holding possible. */
    val onClick: () -> Unit,
)

/**
 * Hold-to-talk on a button (architecture 10.5), as voice messages in Telegram: the press starts, sliding up past
 * `voiceLockDistance` locks, sliding left past `voiceCancelDistance` cancels, lifting the finger ends. The events are
 * taken in the initial pass, so the button's own click (kept for TalkBack) never fires from a touch. A gesture cut off
 * because the button left the screen cancels the recording: half a command is never sent.
 */
internal fun Modifier.micGestures(gestures: MicGestures, lockDistancePx: Float, cancelDistancePx: Float): Modifier =
    pointerInput(lockDistancePx, cancelDistancePx) {
        awaitEachGesture {
            val down = awaitFirstDown(requireUnconsumed = false, pass = PointerEventPass.Initial)
            down.consume()
            gestures.onPress()
            var offset = Offset.Zero
            var decided = false
            try {
                while (true) {
                    val event = awaitPointerEvent(PointerEventPass.Initial)
                    val change = event.changes.firstOrNull { it.id == down.id } ?: break
                    if (change.changedToUpIgnoreConsumed() || !change.pressed) {
                        change.consume()
                        break
                    }
                    offset += change.positionChangeIgnoreConsumed()
                    change.consume()
                    if (!decided && offset.y < -lockDistancePx) {
                        decided = true
                        gestures.onLock()
                    } else if (!decided && offset.x < -cancelDistancePx) {
                        decided = true
                        gestures.onCancel()
                    }
                }
            } catch (e: CancellationException) {
                gestures.onCancel()
                throw e
            }
            gestures.onRelease()
        }
    }

/**
 * The microphone of the bottom bar (architecture 10.3): a floating action button. While a locked recording goes on
 * it shows «Надіслати» — the next press sends.
 */
@Composable
internal fun MicFab(state: AgentUiState, gestures: MicGestures, modifier: Modifier = Modifier) {
    val current by rememberUpdatedState(gestures)
    val density = LocalDensity.current
    val spacing = NailsTheme.spacing
    val recording = state.recording
    FloatingActionButton(
        onClick = { current.onClick() },
        // The strongest button of the app (voice is the main way to work, ТЗ); recording — the red of a running microphone.
        containerColor = if (recording != null) MaterialTheme.colorScheme.errorContainer else MaterialTheme.colorScheme.primary,
        contentColor = if (recording != null) MaterialTheme.colorScheme.onErrorContainer else MaterialTheme.colorScheme.onPrimary,
        modifier = modifier
            .testTag(TAG_MIC)
            .micGestures(
                MicGestures(
                    onPress = { current.onPress() },
                    onLock = { current.onLock() },
                    onCancel = { current.onCancel() },
                    onRelease = { current.onRelease() },
                    onClick = { current.onClick() },
                ),
                lockDistancePx = with(density) { spacing.voiceLockDistance.toPx() },
                cancelDistancePx = with(density) { spacing.voiceCancelDistance.toPx() },
            ),
    ) {
        // A dot: the assistant answered while the sheet was closed (plan 1.6.2).
        BadgedBox(badge = { if (state.unseen) Badge(modifier = Modifier.testTag(TAG_MIC_BADGE)) }) {
            MicIcon(locked = recording?.locked == true)
        }
    }
}

/** The microphone in the text row of the sheet: the same gestures, a smaller button. */
@Composable
internal fun MicIconButton(state: AgentUiState, gestures: MicGestures, enabled: Boolean, modifier: Modifier = Modifier) {
    val current by rememberUpdatedState(gestures)
    val density = LocalDensity.current
    val spacing = NailsTheme.spacing
    FilledIconButton(
        onClick = { current.onClick() },
        enabled = enabled,
        colors = IconButtonDefaults.filledIconButtonColors(),
        modifier = modifier
            .testTag(TAG_SHEET_MIC)
            .then(
                if (!enabled) {
                    Modifier
                } else {
                    Modifier.micGestures(
                        MicGestures(
                            onPress = { current.onPress() },
                            onLock = { current.onLock() },
                            onCancel = { current.onCancel() },
                            onRelease = { current.onRelease() },
                            onClick = { current.onClick() },
                        ),
                        lockDistancePx = with(density) { spacing.voiceLockDistance.toPx() },
                        cancelDistancePx = with(density) { spacing.voiceCancelDistance.toPx() },
                    )
                },
            ),
    ) {
        MicIcon(locked = state.recording?.locked == true)
    }
}

@Composable
private fun MicIcon(locked: Boolean) {
    if (locked) {
        Icon(Icons.AutoMirrored.Filled.Send, contentDescription = stringResource(R.string.agent_recording_send))
    } else {
        Icon(NailsIcons.Mic, contentDescription = stringResource(R.string.agent_mic))
    }
}

internal const val TAG_MIC = "agent_mic"
internal const val TAG_SHEET_MIC = "agent_sheet_mic"
internal const val TAG_MIC_BADGE = "agent_mic_badge"
