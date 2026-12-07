package ua.nails.feature.agent

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.foundation.layout.padding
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
import ua.nails.core.model.AgentCard
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentPlan
import ua.nails.core.model.CardBlock
import ua.nails.core.model.CardItem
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

    private val results = AgentConversation(
        listOf(
            AgentExchange(
                clientTurnId = "c3",
                command = voice,
                createdAt = at,
                upload = AgentUpload.Accepted,
                turn = AgentTurn(
                    "t3", "c3", AgentTurnStatus.Completed, AgentInput.VoiceServer,
                    transcript = "який вільний час є на манікюр післязавтра після обіду?",
                    message = "Ось вільний час на манікюр післязавтра після обіду.",
                    answer = AgentCard(
                        kind = AgentCard.KIND_ANSWER,
                        title = "Ср, 9 грудня, після 13:00",
                        blocks = listOf(CardBlock.Other("slot_chips", "Манікюр гігієнічний (1 год): 13:45★, 14:45, 15:45★, 16:00★")),
                    ),
                ),
            ),
            AgentExchange(
                clientTurnId = "c4",
                command = AgentCommand.Text("запиши Лену на пятнадцяту годину нігті"),
                createdAt = at,
                upload = AgentUpload.Accepted,
                turn = AgentTurn("t4", "c4", AgentTurnStatus.Completed, AgentInput.Text, message = "Перевірте картку.", planId = "p4"),
                plan = AgentPlan(
                    "p4", "proposed", 1,
                    AgentCard(
                        kind = AgentCard.KIND_PLAN,
                        title = "Новий запис: пн, 7 грудня, 15:00",
                        items = listOf(
                            CardItem(
                                seq = 1, type = "create_appointment", status = "warning", enabled = true,
                                blocks = listOf(
                                    CardBlock.Header("Новий запис: Олена Демо (***01)", "Новий запис: Олена Демо (***01)"),
                                    CardBlock.Lines(listOf("Пн, 7 грудня, 15:00–16:00 · Манікюр гігієнічний · 400 грн"), ""),
                                    CardBlock.Warning("У неї вже є запис цього дня о 09:30.", ""),
                                ),
                            ),
                        ),
                    ),
                ),
            ),
            AgentExchange(
                clientTurnId = "c5",
                command = AgentCommand.Text("що в мене завтра?"),
                createdAt = at,
                upload = AgentUpload.Accepted,
                turn = AgentTurn("t5", "c5", AgentTurnStatus.Running, AgentInput.Text),
                progress = "Дивлюся записи вт, 8 грудня…",
            ),
        ),
    )

    @Test
    fun sheetWithResults() = compose.assertDrawnInEveryScheme(name = "agent-results", background = { surfaceContainerLow }, accent = { secondaryContainer }) {
        Surface(color = MaterialTheme.colorScheme.surfaceContainerLow) {
            AgentSheetContent(state = AgentUiState(conversation = results), isOnline = true, actions = AgentSheetActions())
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

    /** Scenario 4 (plan 1.6.3): the cancellation and the new appointment, whom of the two, the nearest free times. */
    @Test
    @Config(qualifiers = "w360dp-h1100dp-xhdpi")
    fun planToConfirm() = compose.assertDrawnInEveryScheme(name = "agent-plan", background = { surface }, accent = { primary }) {
        CardOnly(SampleCards.replace)
    }

    /** Scenario 1: every day «було → стане» with its switch. */
    @Test
    @Config(qualifiers = "w360dp-h1300dp-xhdpi")
    fun scheduleToConfirm() = compose.assertDrawnInEveryScheme(name = "agent-plan-schedule", background = { surface }, accent = { primary }) {
        CardOnly(SampleCards.schedule)
    }

    /** Scenario 5 after «Підтвердити» on stage 1: the text for the clients and the manual actions of every client. */
    @Test
    @Config(qualifiers = "w360dp-h1600dp-xhdpi")
    fun sickDayExecuted() = compose.assertDrawnInEveryScheme(name = "agent-plan-sick-day", background = { surface }, accent = { secondaryContainer }) {
        CardOnly(SampleCards.sickDayExecuted)
    }

    /** The sheet right after a plan was executed: «Виконано» in the card and the snackbar «Відмінити». */
    @Test
    fun sheetAfterTheExecution() = compose.assertDrawnInEveryScheme(name = "agent-executed", background = { surfaceContainerLow }, accent = { inverseSurface }) {
        Surface(color = MaterialTheme.colorScheme.surfaceContainerLow) {
            AgentSheetContent(
                state = AgentUiState(
                    conversation = AgentConversation(
                        listOf(
                            AgentExchange(
                                clientTurnId = "c6",
                                command = AgentCommand.Text("запиши Лену на пятнадцяту годину нігті"),
                                createdAt = at,
                                upload = AgentUpload.Accepted,
                                turn = AgentTurn("t6", "c6", AgentTurnStatus.Completed, AgentInput.Text, message = "Перевірте картку.", planId = "p6"),
                                plan = AgentPlan("p6", AgentPlan.EXECUTED, 2, SampleCards.bookedLena),
                            ),
                        ),
                    ),
                    undoOffer = UndoOffer("c6", SampleCards.bookedLena.title),
                ),
                isOnline = true,
                actions = AgentSheetActions(),
            )
        }
    }

    @androidx.compose.runtime.Composable
    private fun CardOnly(card: AgentCard) {
        Surface(color = MaterialTheme.colorScheme.surface) {
            androidx.compose.foundation.layout.Box(Modifier.padding(ua.nails.core.designsystem.theme.NailsTheme.spacing.small)) {
                AgentCardView(card = card, plan = PlanCardState(AgentPlan(card.planId!!, card.status!!, card.version ?: 1, card)))
            }
        }
    }
}
