package ua.nails.feature.agent

import android.os.Looper
import android.os.SystemClock
import androidx.activity.ComponentActivity
import androidx.lifecycle.SavedStateHandle
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertTextEquals
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import java.io.IOException
import java.time.LocalDate
import java.util.concurrent.TimeUnit
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import ua.nails.core.data.agent.AgentUpload
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.designsystem.theme.Spacing
import ua.nails.core.model.AgentCard
import ua.nails.core.model.AgentClarification
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentPlan
import ua.nails.core.model.AgentTurnError
import ua.nails.core.model.AgentTurnStatus
import ua.nails.core.model.CardActions
import ua.nails.core.model.CardBlock
import ua.nails.core.model.CardItem
import ua.nails.core.model.AgentContext
import ua.nails.core.model.MicPressMode
import ua.nails.core.model.VoicePreferences
import ua.nails.core.network.ApiError
import ua.nails.core.network.Problem
import ua.nails.core.testing.FakeAgentRepository
import ua.nails.core.testing.FakeVoicePreferencesRepository
import ua.nails.core.ui.agent.AgentContextHolder
import ua.nails.core.ui.agent.LocalAgentContext
import ua.nails.core.ui.agent.ReportAgentContext
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.NetworkStatus

/**
 * Compose UI test of the microphone's state machine (plan 1.6.1, architecture 10.5, 10.11): the real button, the
 * recording panel and the assistant sheet with gestures — hold and release, a tap, sliding up to lock and left to
 * cancel, 60 s, the tap mode, the text field, «Повторити». The repository and the microphone are fakes, the timer runs
 * on Robolectric's clock. Robolectric SDK 36.
 */
@RunWith(RobolectricTestRunner::class)
class AgentUiTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val repository = FakeAgentRepository()
    private val recorder = FakeVoiceRecorder()
    private val permission = FakeMicPermission()
    private val dayContext = AgentContext(screen = AgentContext.SCREEN_DAY, date = LocalDate.of(2026, 12, 9))

    private fun show(mode: MicPressMode = MicPressMode.Hold, online: Boolean = true): AgentViewModel {
        val vm = AgentViewModel(
            repository = repository,
            recorder = recorder,
            permission = permission,
            clock = { SystemClock.uptimeMillis() },
            voicePreferences = FakeVoicePreferencesRepository(VoicePreferences(pressMode = mode)),
            savedState = SavedStateHandle(),
        )
        val holder = AgentContextHolder()
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalAgentContext provides holder, LocalNetworkStatus provides NetworkStatus(online)) {
                    Box(Modifier.fillMaxSize()) {
                        ReportAgentContext(dayContext)
                        AgentMicButton(vm, Modifier.align(Alignment.BottomEnd))
                        AgentRecordingOverlay(vm, Modifier.align(Alignment.BottomCenter))
                    }
                    AgentLayer(vm)
                }
            }
        }
        compose.waitForIdle()
        return vm
    }

    /** Moves Robolectric's clock (the recording timer runs on it) and the frames with it. */
    private fun passMs(ms: Long) {
        shadowOf(Looper.getMainLooper()).idleFor(ms, TimeUnit.MILLISECONDS)
        compose.waitForIdle()
    }

    private fun micState(label: String) = compose.onNodeWithTag(TAG_MIC)
        .assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, label))

    private val lockPx get() = with(compose.density) { Spacing().voiceLockDistance.toPx() }
    private val cancelPx get() = with(compose.density) { Spacing().voiceCancelDistance.toPx() }

    @Test
    fun holdTalkAndReleaseSendsAndOpensTheSheet() {
        show()

        compose.onNodeWithTag(TAG_MIC).performTouchInput { down(center) }
        compose.waitForIdle()
        micState("Записую")
        compose.onNodeWithTag(TAG_RECORDING_OVERLAY).assertExists()
        compose.onNodeWithText("Відпустіть — надіслати · вгору — без утримання · вліво — скасувати").assertExists()
        passMs(3_000)
        compose.onNodeWithTag(TAG_RECORDING_TIMER).assertTextEquals("0:03")

        compose.onNodeWithTag(TAG_MIC).performTouchInput { up() }
        compose.waitForIdle()

        val sent = repository.sent.single() as AgentCommand.Voice
        assertEquals("the command carries the open screen", dayContext, sent.context)
        compose.onNodeWithTag(TAG_RECORDING_OVERLAY).assertDoesNotExist()
        compose.onNodeWithTag(TAG_SHEET).assertExists()
        compose.onNodeWithText("Голосова команда · 0:03").assertExists()
        compose.onNodeWithText("Надсилаю…").assertExists()
        micState("Надсилаю…")

        repository.accept(repository.lastId)
        compose.waitForIdle()
        compose.onNodeWithText("Розпізнаю команду…").assertExists()
    }

    @Test
    fun aShortTapOpensTheSheetWithTheHint() {
        show()

        compose.onNodeWithTag(TAG_MIC).performTouchInput {
            down(center)
            up()
        }
        compose.waitForIdle()

        assertTrue(repository.sent.isEmpty())
        compose.onNodeWithTag(TAG_SHEET).assertExists()
        compose.onNodeWithTag(TAG_NOTICE).assertExists()
        compose.onNodeWithText(
            "Затисніть кнопку мікрофона й говоріть, а коли закінчите — відпустіть. Якщо утримувати незручно, у «Налаштуваннях» → «Голос» оберіть «Натиснути, говорити, натиснути ще раз».",
        ).assertExists()
    }

    @Test
    fun slidingUpLocksTheRecordingAndSendSendsIt() {
        show()

        compose.onNodeWithTag(TAG_MIC).performTouchInput {
            down(center)
            moveBy(Offset(0f, -(lockPx + 10f)))
        }
        compose.waitForIdle()
        micState("Записую без утримання")
        compose.onNodeWithTag(TAG_MIC).performTouchInput { up() }
        passMs(2_000)
        compose.onNodeWithTag(TAG_RECORDING_OVERLAY).assertExists()
        assertTrue("releasing a locked recording does not send it", repository.sent.isEmpty())

        compose.onNodeWithTag(TAG_RECORDING_SEND).performClick()
        compose.waitForIdle()

        assertEquals(1, repository.sent.size)
        compose.onNodeWithTag(TAG_SHEET).assertExists()
    }

    @Test
    fun slidingLeftCancelsTheRecording() {
        show()

        compose.onNodeWithTag(TAG_MIC).performTouchInput {
            down(center)
            moveBy(Offset(-(cancelPx + 10f), 0f))
        }
        compose.waitForIdle()
        compose.onNodeWithTag(TAG_RECORDING_OVERLAY).assertDoesNotExist()
        passMs(1_000)
        compose.onNodeWithTag(TAG_MIC).performTouchInput { up() }
        compose.waitForIdle()

        assertTrue(repository.sent.isEmpty())
        assertEquals(1, recorder.cancelled)
        compose.onNodeWithTag(TAG_SHEET).assertDoesNotExist()
    }

    @Test
    fun theRecordingGoesByItselfAtSixtySeconds() {
        show()

        compose.onNodeWithTag(TAG_MIC).performTouchInput {
            down(center)
            moveBy(Offset(0f, -(lockPx + 10f)))
            up()
        }
        passMs(52_000)
        compose.onNodeWithText("Ще 8 с").assertExists()
        passMs(8_200)

        val sent = repository.sent.single() as AgentCommand.Voice
        assertEquals(60_000L, sent.audio.durationMs)
        compose.onNodeWithTag(TAG_SHEET).assertExists()
    }

    @Test
    fun tapModeStartsAndSendsWithTaps() {
        show(MicPressMode.Toggle)

        compose.onNodeWithTag(TAG_MIC).performClick()
        compose.waitForIdle()
        micState("Записую без утримання")
        compose.onNodeWithText("Натисніть «Надіслати», коли закінчите").assertExists()
        passMs(2_000)
        compose.onNodeWithTag(TAG_MIC).performClick()
        compose.waitForIdle()

        assertEquals(1, repository.sent.size)
    }

    @Test
    fun withoutThePermissionTheExplanationComesFirst() {
        permission.granted = false
        show()

        compose.onNodeWithTag(TAG_MIC).performTouchInput {
            down(center)
            up()
        }
        compose.waitForIdle()

        compose.onNodeWithText("Мікрофон для голосових команд").assertExists()
        compose.onNodeWithTag(TAG_PERMISSION_ALLOW).assertExists()
        compose.onNodeWithText("Не зараз").performClick()
        compose.waitForIdle()
        compose.onNodeWithText("Мікрофон для голосових команд").assertDoesNotExist()
        assertEquals(0, recorder.started)
        // Typed commands still work without the microphone.
        compose.onNodeWithTag(TAG_SHEET).assertExists()
        compose.onNodeWithText("Напишіть команду").assertExists()
    }

    @Test
    fun aTypedCommandGoesWithTheScreenAndAFailedOneHasRetry() {
        val vm = show()
        vm.openSheet()
        compose.waitForIdle()
        compose.onNodeWithText("Напишіть команду").assertExists()
        compose.onNodeWithText("Запиши Лену на 15:00 на манікюр").performClick()
        compose.onNodeWithTag(TAG_SEND).performClick()
        compose.waitForIdle()

        assertEquals(AgentCommand.Text("Запиши Лену на 15:00 на манікюр", dayContext), repository.sent.single())
        repository.fail(repository.lastId, AgentUpload.Failed(ApiError.Network(IOException("offline")), canRetry = true))
        compose.waitForIdle()
        compose.onNodeWithText("Немає зв’язку з сервером. Команду не надіслано.").assertExists()
        compose.onNodeWithTag(TAG_RETRY).performClick()
        assertEquals(listOf(repository.lastId), repository.retried)

        compose.onNodeWithTag(TAG_INPUT).performTextInput("що в мене завтра?")
        compose.onNodeWithTag(TAG_SEND).performClick()
        compose.waitForIdle()
        val limit = Problem(429, "ai_daily_limit", "Ліміт", "Денний ліміт AI вичерпано, він оновиться о 00:00. Дії можна виконати вручну.")
        repository.fail(repository.lastId, AgentUpload.Failed(ApiError.RateLimited(null, limit), canRetry = false))
        compose.waitForIdle()
        compose.onNodeWithText("Денний ліміт AI вичерпано, він оновиться о 00:00. Дії можна виконати вручну.").assertExists()
    }

    @Test
    fun offlineTheMicrophoneOfTheSheetAndTheFieldAreOff() {
        val vm = show(online = false)
        vm.openSheet()
        compose.waitForIdle()

        compose.onNodeWithText("Немає зв’язку: помічник працює лише з інтернетом.").assertExists()
        compose.onNodeWithTag(TAG_SHEET_MIC).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_INPUT).assertIsNotEnabled()
    }

    @Test
    fun theTurnShowsItsProgressAndCanBeCancelled() {
        val vm = show()
        vm.openSheet()
        vm.onDraftChange("що в мене завтра?")
        vm.sendDraft(AgentContext.None)
        repository.accept(repository.lastId, AgentTurnStatus.Running)
        repository.update(repository.lastId) { it.copy(progress = "Дивлюся записи вт, 8 грудня…") }
        compose.waitForIdle()

        compose.onNodeWithText("Дивлюся записи вт, 8 грудня…").assertExists()
        compose.onNodeWithTag(TAG_CANCEL_TURN).performClick()
        compose.waitForIdle()

        assertEquals(listOf(repository.lastId), repository.cancelled)
        compose.onNodeWithText("Скасовано").assertExists()
        compose.onNodeWithTag(TAG_CANCEL_TURN).assertDoesNotExist()
    }

    @Test
    fun anAnswerAPlanAndAQuestionAreShown() {
        val vm = show()
        vm.openSheet()
        vm.onDraftChange("відміни всі мої записи на завтра, я захворіла")
        vm.sendDraft(AgentContext.None)
        val card = AgentCard(
            kind = AgentCard.KIND_PLAN,
            planId = "p1",
            title = "Пн, 7 грудня: скасувати 2 записи й закрити день",
            items = listOf(
                CardItem(
                    seq = 1,
                    type = "cancel_appointment",
                    status = "ok",
                    enabled = true,
                    blocks = listOf(
                        CardBlock.Header("Скасувати запис", "Скасувати запис"),
                        CardBlock.Lines(listOf("Ірина С. · Манікюр"), "Ірина С. · Манікюр"),
                        CardBlock.Other("future_block", "Ірина 12:00: Добрий день, Ірино!"),
                    ),
                ),
            ),
        )
        repository.accept(repository.lastId, AgentTurnStatus.Completed) {
            it.copy(transcript = "відміни всі мої записи на завтра, я захворіла", message = "Перевірте картку.", planId = "p1")
        }
        repository.update(repository.lastId) { it.copy(plan = AgentPlan("p1", "proposed", 1, card)) }
        compose.waitForIdle()

        compose.onNodeWithText("Перевірте картку.").assertExists()
        compose.onNodeWithText("Пн, 7 грудня: скасувати 2 записи й закрити день").assertExists()
        compose.onNodeWithText("Ірина 12:00: Добрий день, Ірино!").assertExists()
        compose.onNodeWithTag(TAG_PLAN_STATUS).assertTextEquals("Поки нічого не змінено: план чекає підтвердження.")

        // The plan confirmed on another device: its card says so.
        repository.update(repository.lastId) { it.copy(plan = AgentPlan("p1", "executed", 2, card.copy(status = "executed"))) }
        compose.waitForIdle()
        compose.onNodeWithTag(TAG_PLAN_STATUS, useUnmergedTree = true).assertExists()
        compose.onNodeWithText("Виконано").assertExists()
        micState("Виконано")

        // A question: its options are ready commands.
        vm.onDraftChange("запиши Надю на завтра")
        vm.sendDraft(AgentContext.None)
        repository.accept(repository.lastId, AgentTurnStatus.Completed) {
            it.copy(clarification = AgentClarification("Яку Надію записати?", listOf("Надія Коваль", "Надія Шевчук")))
        }
        compose.waitForIdle()
        compose.onNodeWithText("Яку Надію записати?").assertExists()
        compose.onNodeWithText("Надія Шевчук").performClick()
        assertEquals(AgentCommand.Text("Надія Шевчук", dayContext), repository.sent.last())
    }

    @Test
    fun aFailedTurnSaysWhy() {
        val vm = show()
        vm.openSheet()
        vm.onDraftChange("що в мене завтра?")
        vm.sendDraft(AgentContext.None)
        repository.accept(repository.lastId, AgentTurnStatus.Failed) {
            it.copy(error = AgentTurnError("turn_timeout", "Помічник не встиг відповісти. Спробуйте ще раз."))
        }
        compose.waitForIdle()

        compose.onNodeWithText("Помічник не встиг відповісти. Спробуйте ще раз.").assertExists()
        micState("Не вдалося")
    }

    @Test
    fun anAnswerWithTheSheetClosedPutsADotOnTheMicrophone() {
        val vm = show()
        vm.onDraftChange("що в мене завтра?")
        vm.sendDraft(AgentContext.None)
        repository.accept(repository.lastId, AgentTurnStatus.Running)
        compose.waitForIdle()
        compose.onNodeWithTag(TAG_MIC_BADGE).assertDoesNotExist()

        repository.accept(repository.lastId, AgentTurnStatus.Completed) { it.copy(message = "Завтра три записи.") }
        compose.waitForIdle()
        compose.onNodeWithTag(TAG_MIC_BADGE, useUnmergedTree = true).assertExists()
        micState("Помічник відповів")

        compose.onNodeWithTag(TAG_MIC).performTouchInput {
            down(center)
            up()
        }
        compose.waitForIdle()
        compose.onNodeWithText("Завтра три записи.").assertExists()
        compose.onNodeWithTag(TAG_MIC_BADGE, useUnmergedTree = true).assertDoesNotExist()
    }

    /**
     * Plan 1.6.3 on the real sheet: «Підтвердити» goes to the repository, the executed plan shows «Виконано» and the
     * snackbar «Відмінити» — in the sheet, and over the screens when the sheet is closed — for 10 s.
     */
    @Test
    fun aConfirmedPlanOffersUndoInTheSheetAndOverTheScreens() {
        val vm = AgentViewModel(
            repository = repository,
            recorder = recorder,
            permission = permission,
            clock = { SystemClock.uptimeMillis() },
            voicePreferences = FakeVoicePreferencesRepository(VoicePreferences()),
            savedState = SavedStateHandle(),
        )
        val holder = AgentContextHolder()
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalAgentContext provides holder, LocalNetworkStatus provides NetworkStatus(true)) {
                    Box(Modifier.fillMaxSize()) { AgentUndoOverlay(vm, Modifier.align(Alignment.BottomCenter)) }
                    AgentLayer(vm)
                }
            }
        }
        vm.openSheet()
        vm.onDraftChange("запиши Лену на пятнадцяту годину нігті")
        vm.sendDraft(AgentContext.None)
        val card = AgentCard(
            kind = AgentCard.KIND_PLAN,
            planId = "p1",
            title = "Новий запис: пн, 7 грудня, 15:00",
            items = listOf(CardItem(1, "create_appointment", "ok", true, listOf(CardBlock.Header("Новий запис: Олена Демо (***01)", "")))),
            actions = CardActions(confirmEnabled = true, confirmLabel = "Записати", rejectLabel = "Відхилити"),
        )
        repository.accept(repository.lastId, AgentTurnStatus.Completed) { it.copy(planId = "p1", message = "Перевірте картку.") }
        repository.update(repository.lastId) { it.copy(plan = AgentPlan("p1", AgentPlan.PROPOSED, 1, card)) }
        compose.waitForIdle()
        assertEquals(AgentPhase.AwaitingConfirmation, vm.state.value.phase)

        compose.onNodeWithTag(TAG_PLAN_CONFIRM).performClick()
        compose.waitForIdle()
        assertEquals(listOf("confirm ${repository.lastId}"), repository.planCalls)
        compose.onNodeWithTag(TAG_PLAN_CONFIRM).assertIsNotEnabled()

        repository.execute(repository.lastId, AgentPlan("p1", AgentPlan.EXECUTED, 1, card.copy(status = AgentPlan.EXECUTED)))
        compose.waitForIdle()
        compose.onNodeWithTag(TAG_UNDO_SNACKBAR).assertExists()
        compose.onNodeWithText("Виконано: Новий запис: пн, 7 грудня, 15:00").assertExists()
        compose.onNodeWithTag(TAG_PLAN_UNDO).assertExists()

        // The sheet closed within 10 s: the snackbar stays over the screens.
        vm.closeSheet()
        compose.waitForIdle()
        compose.onNodeWithTag(TAG_SHEET).assertDoesNotExist()
        compose.onNodeWithTag(TAG_UNDO_SNACKBAR_ACTION).performClick()
        compose.waitForIdle()
        assertEquals(listOf("confirm ${repository.lastId}", "undo ${repository.lastId}"), repository.planCalls)
        compose.onNodeWithTag(TAG_UNDO_SNACKBAR).assertDoesNotExist()

        // Another plan executed, nobody taps: gone after 10 s.
        repository.execute(repository.lastId, AgentPlan("p1", AgentPlan.EXECUTED, 1, card.copy(status = AgentPlan.EXECUTED)))
        compose.waitForIdle()
        compose.onNodeWithTag(TAG_UNDO_SNACKBAR).assertExists()
        passMs(AgentViewModel.UNDO_WINDOW_MS + 200)
        compose.onNodeWithTag(TAG_UNDO_SNACKBAR).assertDoesNotExist()
    }
}
