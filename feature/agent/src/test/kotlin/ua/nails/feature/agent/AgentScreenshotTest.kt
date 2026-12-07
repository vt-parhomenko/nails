package ua.nails.feature.agent

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.junit4.v2.createComposeRule
import java.io.File
import java.io.IOException
import java.time.Instant
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import ua.nails.core.data.agent.AgentConversation
import ua.nails.core.data.agent.AgentExchange
import ua.nails.core.data.agent.AgentUpload
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentInput
import ua.nails.core.model.AgentTurn
import ua.nails.core.model.AgentTurnStatus
import ua.nails.core.model.MicPressMode
import ua.nails.core.model.RecordedAudio
import ua.nails.core.network.ApiError
import ua.nails.core.testing.assertDrawnInEveryScheme

/** The assistant sheet and the recording panel in every scheme and mode (plans 1.6.1, 1.4.12). */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(qualifiers = "w360dp-h640dp-xhdpi")
class AgentScreenshotTest {
    @get:Rule
    val compose = createComposeRule()

    private val at = Instant.parse("2026-12-07T08:00:00Z")
    private val voice = AgentCommand.Voice(RecordedAudio(File("command.m4a"), 7_000))

    private val conversation = AgentConversation(
        listOf(
            AgentExchange(
                clientTurnId = "c1",
                command = voice,
                createdAt = at,
                upload = AgentUpload.Failed(ApiError.Network(IOException("offline")), canRetry = true),
            ),
            AgentExchange(
                clientTurnId = "c2",
                command = AgentCommand.Text("Запиши Лену на 15:00 на манікюр"),
                createdAt = at,
                upload = AgentUpload.Accepted,
                turn = AgentTurn("t2", "c2", AgentTurnStatus.Running, AgentInput.Text, transcript = "Запиши Лену на 15:00 на манікюр"),
            ),
        ),
    )

    @Test
    fun sheetWithCommands() = compose.assertDrawnInEveryScheme(
        name = "agent-sheet",
        background = { surfaceContainerLow },
        accent = { secondaryContainer },
    ) {
        Surface(color = MaterialTheme.colorScheme.surfaceContainerLow) {
            AgentSheetContent(state = AgentUiState(conversation = conversation), isOnline = true, actions = AgentSheetActions())
        }
    }

    @Test
    fun emptySheet() = compose.assertDrawnInEveryScheme(name = "agent-sheet-empty", background = { surfaceContainerLow }, accent = { primary }) {
        Surface(color = MaterialTheme.colorScheme.surfaceContainerLow) {
            AgentSheetContent(state = AgentUiState(notice = AgentNotice.HoldHint), isOnline = true, actions = AgentSheetActions())
        }
    }

    @Test
    fun recordingOverTheScreen() = compose.assertDrawnInEveryScheme(name = "agent-recording", accent = { error }) {
        Surface(color = MaterialTheme.colorScheme.background) {
            Box(Modifier.fillMaxSize()) {
                Surface(
                    color = MaterialTheme.colorScheme.surfaceContainerHigh,
                    shape = MaterialTheme.shapes.large,
                    modifier = Modifier.align(Alignment.BottomCenter),
                ) {
                    RecordingPanel(
                        recording = RecordingState(locked = false, elapsedMs = 7_400, level = 0.6f),
                        pressMode = MicPressMode.Hold,
                        onCancel = {},
                        onSend = {},
                    )
                }
            }
        }
    }
}
