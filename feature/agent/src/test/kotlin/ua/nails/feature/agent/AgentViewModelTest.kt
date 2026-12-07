package ua.nails.feature.agent

import androidx.lifecycle.SavedStateHandle
import java.io.IOException
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.StandardTestDispatcher
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import ua.nails.core.data.agent.AgentUpload
import ua.nails.core.model.AgentCard
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentContext
import ua.nails.core.model.AgentPlan
import ua.nails.core.model.AgentTurnStatus
import ua.nails.core.model.MicPressMode
import ua.nails.core.model.PlanEdit
import ua.nails.core.model.VoicePreferences
import ua.nails.core.network.ApiError
import ua.nails.core.testing.FakeAgentRepository
import ua.nails.core.testing.FakeVoicePreferencesRepository
import ua.nails.core.testing.MainDispatcherRule
import java.time.LocalDate

/** The state machine of the voice layer (architecture 10.5) on virtual time. */
@OptIn(ExperimentalCoroutinesApi::class)
class AgentViewModelTest {
    @get:Rule
    val main = MainDispatcherRule(StandardTestDispatcher())

    private val repository = FakeAgentRepository()
    private val recorder = FakeVoiceRecorder()
    private val permission = FakeMicPermission()
    private val dayContext = AgentContext(screen = AgentContext.SCREEN_DAY, date = LocalDate.of(2026, 12, 9))

    private fun TestScope.viewModel(mode: MicPressMode = MicPressMode.Hold, saved: SavedStateHandle = SavedStateHandle()): AgentViewModel {
        val vm = AgentViewModel(
            repository = repository,
            recorder = recorder,
            permission = permission,
            clock = { testScheduler.currentTime },
            voicePreferences = FakeVoicePreferencesRepository(VoicePreferences(pressMode = mode)),
            savedState = saved,
        )
        runCurrent()
        return vm
    }

    @Test
    fun holdTalkReleaseSendsTheRecordingWithTheScreensContext() = runTest(main.dispatcher) {
        val vm = viewModel()
        assertEquals(AgentPhase.Idle, vm.state.value.phase)

        vm.onMicPress(dayContext)
        assertEquals(AgentPhase.Recording, vm.state.value.phase)
        assertEquals(AgentEffect.Vibrate, vm.effects.first())
        advanceTimeBy(3_050)
        runCurrent()
        assertEquals(3_000L, vm.state.value.recording?.elapsedMs)
        assertEquals(0.5f, vm.state.value.recording?.level)

        vm.onMicRelease()
        val sent = repository.sent.single() as AgentCommand.Voice
        assertEquals(dayContext, sent.context)
        assertEquals(3_050L, sent.audio.durationMs)
        assertTrue(vm.state.value.sheetOpen)
        assertNull(vm.state.value.recording)
        runCurrent()
        assertEquals(AgentPhase.Uploading, vm.state.value.phase)

        repository.accept(repository.lastId)
        runCurrent()
        assertEquals("the server recognises the voice next", AgentPhase.Transcribing, vm.state.value.phase)
        repository.accept(repository.lastId, AgentTurnStatus.Running) { it.copy(transcript = "запиши Лену на 15") }
        runCurrent()
        assertEquals(AgentPhase.Running, vm.state.value.phase)
        repository.accept(repository.lastId, AgentTurnStatus.Completed) { it.copy(planId = "p1") }
        runCurrent()
        assertEquals(AgentPhase.AwaitingConfirmation, vm.state.value.phase)
    }

    @Test
    fun aPressShorterThanHalfASecondIsATapWithTheHint() = runTest(main.dispatcher) {
        val vm = viewModel()

        vm.onMicPress(dayContext)
        advanceTimeBy(300)
        vm.onMicRelease()

        assertTrue(repository.sent.isEmpty())
        assertEquals(1, recorder.cancelled)
        assertTrue(vm.state.value.sheetOpen)
        assertEquals(AgentNotice.HoldHint, vm.state.value.notice)
        assertEquals(AgentPhase.Idle, vm.state.value.phase)
    }

    @Test
    fun slidingUpLocksAndTheNextPressOrSendFinishes() = runTest(main.dispatcher) {
        val vm = viewModel()

        vm.onMicPress(dayContext)
        advanceTimeBy(1_000)
        vm.lockRecording()
        assertEquals(AgentPhase.Locked, vm.state.value.phase)
        vm.onMicRelease()
        assertEquals("releasing a locked recording does not end it", AgentPhase.Locked, vm.state.value.phase)
        advanceTimeBy(4_000)

        vm.sendRecording()
        assertEquals(1, repository.sent.size)
        runCurrent()
        assertEquals(AgentPhase.Uploading, vm.state.value.phase)

        // Locked again: now the microphone itself sends.
        vm.onMicPress(dayContext)
        advanceTimeBy(1_000)
        vm.lockRecording()
        vm.onMicPress(dayContext)
        vm.onMicRelease()
        assertEquals(2, repository.sent.size)
    }

    @Test
    fun slidingLeftCancels() = runTest(main.dispatcher) {
        val vm = viewModel()

        vm.onMicPress(dayContext)
        advanceTimeBy(2_000)
        vm.cancelRecording()
        vm.onMicRelease()

        assertTrue(repository.sent.isEmpty())
        assertEquals(1, recorder.cancelled)
        assertEquals(AgentPhase.Idle, vm.state.value.phase)
        assertFalse("a cancelled recording opens nothing", vm.state.value.sheetOpen)
    }

    @Test
    fun theRecordingStopsAndGoesByItselfAtSixtySeconds() = runTest(main.dispatcher) {
        val vm = viewModel()

        vm.onMicPress(dayContext)
        vm.lockRecording()
        advanceTimeBy(50_100)
        runCurrent()
        assertEquals(9_900L, vm.state.value.recording?.leftMs)
        advanceTimeBy(10_000)
        runCurrent()

        val sent = repository.sent.single() as AgentCommand.Voice
        assertEquals(60_000L, sent.audio.durationMs)
        assertNull(vm.state.value.recording)
    }

    @Test
    fun tapModeStartsWithATapAndSendsWithTheNext() = runTest(main.dispatcher) {
        val vm = viewModel(MicPressMode.Toggle)

        vm.onMicPress(dayContext)
        vm.onMicRelease()
        assertEquals("the tap mode records without holding", AgentPhase.Locked, vm.state.value.phase)
        advanceTimeBy(2_000)
        vm.onMicPress(dayContext)
        vm.onMicRelease()

        assertEquals(1, repository.sent.size)
        runCurrent()
        assertEquals(AgentPhase.Uploading, vm.state.value.phase)
    }

    @Test
    fun accessibilityClickFollowsTheMode() = runTest(main.dispatcher) {
        val hold = viewModel()
        hold.onMicClick(dayContext)
        assertEquals("TalkBack in the hold mode: the hint names the tap mode", AgentNotice.HoldHint, hold.state.value.notice)
        assertEquals(0, recorder.started)

        val toggle = viewModel(MicPressMode.Toggle)
        toggle.onMicClick(dayContext)
        assertEquals(AgentPhase.Locked, toggle.state.value.phase)
        advanceTimeBy(1_500)
        toggle.onMicClick(dayContext)
        assertEquals(1, repository.sent.size)
    }

    @Test
    fun withoutThePermissionItAsksFirst() = runTest(main.dispatcher) {
        permission.granted = false
        val vm = viewModel()

        vm.onMicPress(dayContext)
        vm.onMicRelease()

        assertEquals(AgentEffect.AskMicPermission, vm.effects.first())
        assertEquals(0, recorder.started)
        assertEquals(AgentPhase.Idle, vm.state.value.phase)
    }

    @Test
    fun aBusyMicrophoneOrAnEmptyRecordingIsSaidInTheSheet() = runTest(main.dispatcher) {
        val vm = viewModel()
        recorder.available = false
        vm.onMicPress(dayContext)
        assertEquals(AgentNotice.MicUnavailable, vm.state.value.notice)
        assertTrue(vm.state.value.sheetOpen)

        recorder.available = true
        recorder.recordsAudio = false
        vm.onMicPress(dayContext)
        assertNull("a new recording clears the notice", vm.state.value.notice)
        advanceTimeBy(800)
        vm.onMicRelease()
        assertEquals(AgentNotice.RecordingTooShort, vm.state.value.notice)
        assertTrue(repository.sent.isEmpty())
    }

    @Test
    fun theAppLeavingTheForegroundOrTheSheetClosingDropsTheRecording() = runTest(main.dispatcher) {
        val vm = viewModel()
        vm.onMicPress(dayContext)
        advanceTimeBy(2_000)
        vm.onAppHidden()
        assertNull(vm.state.value.recording)
        assertEquals(1, recorder.cancelled)

        vm.openSheet()
        vm.onMicPress(dayContext)
        vm.lockRecording()
        vm.closeSheet()
        assertNull(vm.state.value.recording)
        assertFalse(vm.state.value.sheetOpen)
        assertTrue(repository.sent.isEmpty())
    }

    @Test
    fun typedCommandsGoWithTheContextAndClearTheField() = runTest(main.dispatcher) {
        val vm = viewModel()
        vm.onDraftChange("   ")
        vm.sendDraft(dayContext)
        assertTrue("blank is not a command", repository.sent.isEmpty())

        vm.onDraftChange(" що в мене завтра? ")
        vm.sendDraft(dayContext)

        assertEquals(AgentCommand.Text("що в мене завтра?", dayContext), repository.sent.single())
        assertEquals("", vm.state.value.draft)
    }

    @Test
    fun aFailedUploadIsAnErrorWithRetry() = runTest(main.dispatcher) {
        val vm = viewModel()
        vm.onDraftChange("що в мене завтра?")
        vm.sendDraft(AgentContext.None)
        repository.fail(repository.lastId, AgentUpload.Failed(ApiError.Network(IOException("offline")), canRetry = true))
        runCurrent()
        assertEquals(AgentPhase.Error, vm.state.value.phase)

        vm.retry(repository.lastId)
        runCurrent()
        assertEquals(listOf(repository.lastId), repository.retried)
        assertEquals(AgentPhase.Uploading, vm.state.value.phase)

        vm.newConversation()
        runCurrent()
        assertEquals(1, repository.cleared)
        assertEquals(AgentPhase.Idle, vm.state.value.phase)
    }

    @Test
    fun anAnswerThatCameWhileTheSheetWasClosedPutsADotOnTheMicrophone() = runTest(main.dispatcher) {
        val vm = viewModel()
        vm.onDraftChange("що в мене завтра?")
        vm.sendDraft(AgentContext.None)
        repository.accept(repository.lastId, AgentTurnStatus.Running)
        runCurrent()
        vm.closeSheet()
        assertFalse(vm.state.value.unseen)

        repository.accept(repository.lastId, AgentTurnStatus.Completed) { it.copy(message = "Завтра три записи.") }
        runCurrent()
        assertTrue(vm.state.value.unseen)

        vm.openSheet()
        runCurrent()
        assertFalse(vm.state.value.unseen)
    }

    @Test
    fun anOpenSheetStaysOpenWhenAndroidRecreatesTheApp() = runTest(main.dispatcher) {
        val saved = SavedStateHandle()
        val before = viewModel(saved = saved)
        before.openSheet()
        runCurrent()

        val after = viewModel(saved = saved)

        assertTrue(after.state.value.sheetOpen)
    }

    @Test
    fun cancellingATurnAndAnsweringAQuestion() = runTest(main.dispatcher) {
        val vm = viewModel()
        vm.onDraftChange("запиши Надю на завтра")
        vm.sendDraft(dayContext)
        repository.accept(repository.lastId, AgentTurnStatus.Running)
        runCurrent()

        vm.cancelTurn(repository.lastId)
        runCurrent()
        assertEquals(listOf(repository.lastId), repository.cancelled)
        assertEquals(AgentPhase.Idle, vm.state.value.phase)

        vm.sendText("  Надія Коваль ", dayContext)
        assertEquals(AgentCommand.Text("Надія Коваль", dayContext), repository.sent.last())
    }

    @Test
    fun anExecutedPlanOffersUndoForTenSeconds() = runTest(main.dispatcher) {
        val vm = viewModel()
        val id = repository.send(AgentCommand.Text("запиши Лену на 15"))
        val card = AgentCard(kind = AgentCard.KIND_PLAN, planId = "p1", title = "Новий запис: пн, 7 грудня, 15:00")
        repository.accept(id, AgentTurnStatus.Completed) { it.copy(planId = "p1") }
        repository.update(id) { it.copy(plan = AgentPlan("p1", AgentPlan.PROPOSED, 1, card)) }
        runCurrent()
        assertEquals(AgentPhase.AwaitingConfirmation, vm.state.value.phase)

        vm.confirmPlan(id)
        assertEquals(listOf("confirm $id"), repository.planCalls)
        repository.execute(id, AgentPlan("p1", AgentPlan.EXECUTED, 1, card.copy(status = AgentPlan.EXECUTED)))
        runCurrent()
        assertEquals(AgentPhase.Executed, vm.state.value.phase)
        assertEquals(UndoOffer(id, "Новий запис: пн, 7 грудня, 15:00"), vm.state.value.undoOffer)

        advanceTimeBy(AgentViewModel.UNDO_WINDOW_MS - 100)
        runCurrent()
        vm.undoFromSnackbar()
        assertEquals(listOf("confirm $id", "undo $id"), repository.planCalls)
        assertNull(vm.state.value.undoOffer)

        // The next plan: no tap within 10 s — the offer is gone, nothing is undone.
        repository.execute(id, AgentPlan("p1", AgentPlan.EXECUTED, 1, card.copy(status = AgentPlan.EXECUTED)))
        runCurrent()
        advanceTimeBy(AgentViewModel.UNDO_WINDOW_MS + 1)
        runCurrent()
        assertNull(vm.state.value.undoOffer)
        vm.undoFromSnackbar()
        assertEquals(2, repository.planCalls.size)
    }

    @Test
    fun aRejectedPlanIsTheLastPhase() = runTest(main.dispatcher) {
        val vm = viewModel()
        val id = repository.send(AgentCommand.Text("запиши Лену на 15"))
        repository.accept(id, AgentTurnStatus.Completed) { it.copy(planId = "p1") }
        repository.update(id) { it.copy(plan = AgentPlan("p1", AgentPlan.REJECTED, 1, AgentCard(kind = AgentCard.KIND_PLAN, planId = "p1"))) }
        runCurrent()

        assertEquals(AgentPhase.Rejected, vm.state.value.phase)
        vm.rejectPlan(id)
        vm.editPlan(id, 1, PlanEdit.Select("client", "c2"))
        assertEquals(listOf("reject $id", "edit $id"), repository.planCalls)
        assertEquals(listOf(1 to PlanEdit.Select("client", "c2")), repository.edits)
    }
}
