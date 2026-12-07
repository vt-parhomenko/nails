package ua.nails.feature.agent

import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import javax.inject.Inject
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import ua.nails.core.data.VoicePreferencesRepository
import ua.nails.core.data.agent.AgentConversation
import ua.nails.core.data.agent.AgentExchange
import ua.nails.core.data.agent.AgentRepository
import ua.nails.core.data.agent.AgentUpload
import ua.nails.core.data.agent.PlanExecution
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentContext
import ua.nails.core.model.AgentPlan
import ua.nails.core.model.AgentTurnStatus
import ua.nails.core.model.MicPressMode
import ua.nails.core.model.PlanEdit
import ua.nails.core.model.RecordedAudio

/**
 * The states of the voice layer (architecture 10.5): `Idle → Recording → (Locked) → Uploading → Transcribing → Running
 * → AwaitingConfirmation → Executed | Rejected`, or `Answered`, or `Error`. The first three are the microphone's own,
 * the rest belong to the last command and its plan (plan 1.6.3).
 */
enum class AgentPhase {
    Idle,
    Recording,
    Locked,
    Uploading,
    Transcribing,
    Running,
    AwaitingConfirmation,
    Executed,
    Rejected,
    Answered,
    Error,
}

/** The snackbar «Відмінити» for a plan this device has just executed (architecture 8.5.6): [title] — what was done. */
data class UndoOffer(val clientTurnId: String, val title: String?)

/** A recording in progress: [locked] — it goes on without holding the button. */
data class RecordingState(val locked: Boolean, val elapsedMs: Long = 0, val level: Float = 0f) {
    val leftMs: Long get() = (RecordedAudio.MAX_DURATION_MS - elapsedMs).coerceAtLeast(0)
}

data class AgentUiState(
    val pressMode: MicPressMode = MicPressMode.Default,
    val recording: RecordingState? = null,
    val sheetOpen: Boolean = false,
    /** A line in the sheet about the microphone itself; gone with the next recording or command. */
    val notice: AgentNotice? = null,
    /** The text field of the sheet. */
    val draft: String = "",
    val conversation: AgentConversation = AgentConversation(),
    /** The last command finished while the sheet was closed: a dot on the microphone until the sheet opens. */
    val unseen: Boolean = false,
    /** A plan was just executed here: «Відмінити» for [AgentViewModel.UNDO_WINDOW_MS] (plan 1.6.3). */
    val undoOffer: UndoOffer? = null,
) {
    val phase: AgentPhase
        get() = when {
            recording?.locked == true -> AgentPhase.Locked
            recording != null -> AgentPhase.Recording
            else -> conversation.last?.phase() ?: AgentPhase.Idle
        }
}

/** Where the command is: on its way, recognised, run by the assistant, done. */
internal fun AgentExchange.phase(): AgentPhase = when (upload) {
    is AgentUpload.Sending -> AgentPhase.Uploading
    is AgentUpload.Failed -> AgentPhase.Error
    is AgentUpload.Interrupted -> AgentPhase.Error
    AgentUpload.Accepted -> when (turn?.status) {
        null, AgentTurnStatus.Queued, AgentTurnStatus.Transcribing ->
            if (command is AgentCommand.Voice && turn?.transcript == null) AgentPhase.Transcribing else AgentPhase.Running
        AgentTurnStatus.Running -> AgentPhase.Running
        AgentTurnStatus.Completed -> when {
            plan?.isExecuted == true || plan?.status == AgentPlan.REVERTED -> AgentPhase.Executed
            plan?.status == AgentPlan.REJECTED -> AgentPhase.Rejected
            turn?.planId != null -> AgentPhase.AwaitingConfirmation
            else -> AgentPhase.Answered
        }
        AgentTurnStatus.Failed -> AgentPhase.Error
        AgentTurnStatus.Cancelled -> AgentPhase.Idle
    }
}

enum class AgentNotice {
    /** «Затисніть і говоріть»: a tap shorter than [AgentViewModel.TAP_MS] in the hold mode (architecture 10.5). */
    HoldHint,

    /** Another app holds the microphone, or it could not be opened. */
    MicUnavailable,

    /** Nothing usable was recorded (stopped right after the start). */
    RecordingTooShort,
}

/** The command is on its way or the assistant still works on it. */
internal fun AgentExchange.isBusy(): Boolean = upload is AgentUpload.Sending || isRunning

sealed interface AgentEffect {
    /** The microphone needs `RECORD_AUDIO`: explain and ask (architecture 10.5). */
    data object AskMicPermission : AgentEffect

    /** A recording started or was locked: a short vibration. */
    data object Vibrate : AgentEffect
}

/**
 * The microphone and the assistant sheet (architecture 10.3, 10.5; plan 1.6.1). One for the signed-in session: the
 * same state under every tab, while the commands themselves live in [AgentRepository].
 *
 * Hold mode (default): pressing starts recording at once (nothing said is lost); sliding up locks it (talk without
 * holding), sliding left cancels it; releasing sends it. A press shorter than [TAP_MS] is a tap: the recording is
 * dropped and the sheet opens with «Затисніть і говоріть». Tap mode (for TalkBack, «Налаштування» → «Голос»): a tap
 * starts, the next one sends. A recording stops and goes by itself at 60 s; it is dropped when the app goes to the
 * background (Android gives no microphone there).
 */
@HiltViewModel
class AgentViewModel @Inject constructor(
    private val repository: AgentRepository,
    private val recorder: VoiceRecorder,
    private val permission: MicPermission,
    private val clock: ElapsedClock,
    voicePreferences: VoicePreferencesRepository,
    savedState: SavedStateHandle,
) : ViewModel() {

    // An open sheet stays open when Android recreates the app in the background (plan 1.6.2).
    private val _state = MutableStateFlow(AgentUiState(sheetOpen = savedState.get<Boolean>(KEY_SHEET_OPEN) == true))
    val state: StateFlow<AgentUiState> = _state.asStateFlow()

    private val _effects = Channel<AgentEffect>(Channel.BUFFERED)
    val effects: Flow<AgentEffect> = _effects.receiveAsFlow()

    private var startedAt = 0L
    private var recordingContext = AgentContext.None
    private var ticker: Job? = null
    private var undoTimer: Job? = null

    init {
        viewModelScope.launch { voicePreferences.preferences.collect { prefs -> _state.update { it.copy(pressMode = prefs.pressMode) } } }
        viewModelScope.launch {
            repository.conversation.collect { conversation ->
                _state.update { state ->
                    val before = state.conversation.last
                    val after = conversation.last
                    val finished = before != null && after != null && before.clientTurnId == after.clientTurnId && before.isBusy() && !after.isBusy()
                    state.copy(conversation = conversation, unseen = state.unseen || (finished && !state.sheetOpen))
                }
            }
        }
        viewModelScope.launch { repository.executions.collect(::offerUndo) }
        viewModelScope.launch {
            _state.map { it.sheetOpen }.distinctUntilChanged().collect { open ->
                savedState[KEY_SHEET_OPEN] = open
                // Whatever way the sheet opened, the master sees the answer now.
                if (open) _state.update { it.copy(unseen = false) }
            }
        }
    }

    /** A finger on the microphone ([context] — the open screen). */
    fun onMicPress(context: AgentContext) {
        val recording = _state.value.recording
        if (recording != null) {
            // Locked (or the tap mode): the button now sends.
            if (recording.locked) sendRecording()
            return
        }
        if (!permission.granted()) {
            _effects.trySend(AgentEffect.AskMicPermission)
            return
        }
        if (!recorder.start()) {
            _state.update { it.copy(sheetOpen = true, notice = AgentNotice.MicUnavailable) }
            return
        }
        startedAt = clock.millis()
        recordingContext = context
        _state.update { it.copy(recording = RecordingState(locked = it.pressMode == MicPressMode.Toggle), notice = null) }
        _effects.trySend(AgentEffect.Vibrate)
        ticker?.cancel()
        ticker = viewModelScope.launch {
            while (isActive) {
                delay(TICK_MS)
                val elapsed = clock.millis() - startedAt
                if (elapsed >= RecordedAudio.MAX_DURATION_MS) {
                    sendRecording()
                    break
                }
                val level = recorder.level()
                _state.update { state -> state.copy(recording = state.recording?.copy(elapsedMs = elapsed, level = level)) }
            }
        }
    }

    /** The finger left the microphone. */
    fun onMicRelease() {
        val recording = _state.value.recording ?: return
        if (recording.locked) return
        if (clock.millis() - startedAt < TAP_MS) {
            stopTicker()
            recorder.cancel()
            _state.update { it.copy(recording = null, sheetOpen = true, notice = AgentNotice.HoldHint) }
        } else {
            sendRecording()
        }
    }

    /** Slid up: recording goes on without holding. */
    fun lockRecording() {
        val recording = _state.value.recording ?: return
        if (recording.locked) return
        _state.update { it.copy(recording = recording.copy(locked = true)) }
        _effects.trySend(AgentEffect.Vibrate)
    }

    /** Slid left, «Скасувати», the sheet closed, the app went to the background: the recording is dropped. */
    fun cancelRecording() {
        if (_state.value.recording == null) return
        stopTicker()
        recorder.cancel()
        _state.update { it.copy(recording = null) }
    }

    /** «Надіслати», releasing the button, or 60 s. */
    fun sendRecording() {
        val recording = _state.value.recording ?: return
        stopTicker()
        val elapsed = (clock.millis() - startedAt).coerceAtMost(RecordedAudio.MAX_DURATION_MS)
        val file = recorder.stop()
        if (file == null) {
            _state.update { it.copy(recording = null, sheetOpen = true, notice = AgentNotice.RecordingTooShort) }
            return
        }
        _state.update { it.copy(recording = null, sheetOpen = true, notice = null) }
        repository.send(AgentCommand.Voice(RecordedAudio(file, elapsed.coerceAtLeast(recording.elapsedMs)), recordingContext))
    }

    /**
     * A tap from TalkBack or a switch (no holding possible): in the tap mode it starts or sends a recording, in the
     * hold mode it opens the sheet with the hint (which names the tap mode).
     */
    fun onMicClick(context: AgentContext) {
        when {
            _state.value.pressMode == MicPressMode.Toggle -> onMicPress(context)
            _state.value.recording != null -> sendRecording()
            else -> _state.update { it.copy(sheetOpen = true, notice = AgentNotice.HoldHint) }
        }
    }

    fun openSheet() = _state.update { it.copy(sheetOpen = true) }

    fun closeSheet() {
        cancelRecording()
        _state.update { it.copy(sheetOpen = false, notice = null) }
    }

    fun onDraftChange(text: String) = _state.update { it.copy(draft = text) }

    /** The text field's command ([context] — the screen under the sheet). */
    fun sendDraft(context: AgentContext) {
        val text = _state.value.draft.trim()
        if (text.isEmpty()) return
        repository.send(AgentCommand.Text(text, context))
        _state.update { it.copy(draft = "", notice = null) }
    }

    /** A clarification option of the assistant (plan 1.6.2): the answer is a new command with that text. */
    fun sendText(text: String, context: AgentContext) {
        val command = text.trim()
        if (command.isEmpty()) return
        repository.send(AgentCommand.Text(command, context))
        _state.update { it.copy(notice = null) }
    }

    fun retry(clientTurnId: String) = repository.retry(clientTurnId)

    /** «Скасувати» a running turn: it gives no result (plan 1.6.2). */
    fun cancelTurn(clientTurnId: String) = repository.cancel(clientTurnId)

    /** «Нова розмова»: the commands of this conversation are forgotten on the device. */
    fun newConversation() = repository.clear()

    /** A choice, another time, a switch, a text, a client off the list in the plan card of [clientTurnId] (plan 1.6.3). */
    fun editPlan(clientTurnId: String, seq: Int, edit: PlanEdit) = repository.editPlan(clientTurnId, seq, edit)

    fun confirmPlan(clientTurnId: String) = repository.confirmPlan(clientTurnId)

    fun rejectPlan(clientTurnId: String) = repository.rejectPlan(clientTurnId)

    /** «Відкотити» in the card, after the master agreed in the dialog. */
    fun undoPlan(clientTurnId: String) {
        dismissUndo()
        repository.undoPlan(clientTurnId)
    }

    /** «Відмінити» of the snackbar: put back at once, the tap is the master's explicit decision (architecture 8.5.6). */
    fun undoFromSnackbar() {
        val offer = _state.value.undoOffer ?: return
        dismissUndo()
        repository.undoPlan(offer.clientTurnId)
    }

    fun dismissUndo() {
        undoTimer?.cancel()
        undoTimer = null
        _state.update { it.copy(undoOffer = null) }
    }

    private fun offerUndo(execution: PlanExecution) {
        undoTimer?.cancel()
        _state.update { it.copy(undoOffer = UndoOffer(execution.clientTurnId, execution.title)) }
        undoTimer = viewModelScope.launch {
            delay(UNDO_WINDOW_MS)
            _state.update { state -> if (state.undoOffer?.clientTurnId == execution.clientTurnId) state.copy(undoOffer = null) else state }
        }
    }

    /** The app left the foreground: Android gives no microphone there. */
    fun onAppHidden() = cancelRecording()

    private fun stopTicker() {
        ticker?.cancel()
        ticker = null
    }

    override fun onCleared() {
        recorder.cancel()
    }

    companion object {
        /** A press shorter than this is a tap, not a recording (architecture 10.5). */
        const val TAP_MS = 500L

        /** How often the timer and the level bar move. */
        const val TICK_MS = 100L

        /** How long the snackbar «Відмінити» stays after a plan was executed (architecture 8.5.6). */
        const val UNDO_WINDOW_MS = 10_000L

        private const val KEY_SHEET_OPEN = "agent_sheet_open"
    }
}
