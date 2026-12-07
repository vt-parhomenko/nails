package ua.nails.core.data.agent

import java.io.File
import java.time.Clock
import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.format.DateTimeParseException
import java.util.UUID
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.atomic.AtomicLong
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asSharedFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import ua.nails.core.data.ApplicationScope
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.data.refresh.RefreshScope
import ua.nails.core.datastore.AgentConversationStore
import ua.nails.core.datastore.StoredAgentConversation
import ua.nails.core.datastore.StoredAgentExchange
import ua.nails.core.model.AgentCard
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentContext
import ua.nails.core.model.AgentEvent
import ua.nails.core.model.AgentInput
import ua.nails.core.model.AgentPlan
import ua.nails.core.model.AgentTurn
import ua.nails.core.model.AgentTurnError
import ua.nails.core.model.AgentTurnStatus
import ua.nails.core.model.NewAgentTurn
import ua.nails.core.model.PlanEdit
import ua.nails.core.model.RecordedAudio
import ua.nails.core.model.Uuid7
import ua.nails.core.network.AgentNetworkDataSource
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.ProblemCode
import ua.nails.core.network.agentPlan
import ua.nails.core.network.agentPlanCard
import ua.nails.core.network.problem
import ua.nails.core.network.problemCode

/** Where a command is on its way to the server. */
sealed interface AgentUpload {
    /** [attempt] 1 is the first try; up to [AgentRepository.UPLOAD_RETRIES] more follow a broken connection. */
    data class Sending(val attempt: Int) : AgentUpload

    /** The server took the command (202): the turn runs there. */
    data object Accepted : AgentUpload

    /**
     * The command did not reach the server or was refused. [canRetry] — the command is still on the device (a voice
     * recording is kept 10 minutes) and the error may pass, so «Повторити» sends it again with the same id.
     */
    data class Failed(val error: ApiError, val canRetry: Boolean) : AgentUpload

    /**
     * Android closed the app while the command was on its way (plan 1.6.2): whether the server got it is unknown.
     * «Повторити» with the same id is safe — a command the server already has comes back as the same turn.
     */
    data class Interrupted(val canRetry: Boolean) : AgentUpload
}

/** One command of the master and what became of it. */
data class AgentExchange(
    /** `client_turn_id` (UUIDv7): the same for every retry, so the server never runs a command twice. */
    val clientTurnId: String,
    val command: AgentCommand,
    val createdAt: Instant,
    val upload: AgentUpload,
    /** The turn as the server last described it (POST, GET, events); null until it took the command. */
    val turn: AgentTurn? = null,
    /** The last `turn.status` while the turn runs («Шукаю клієнток «Надя»…»). */
    val progress: String? = null,
    /** The turn's plan with its latest card (`turn.plan`, GET /agent/plans/{id}, `plan.updated`, `plan.executed`). */
    val plan: AgentPlan? = null,
    /** What the master is doing with [plan] right now (one thing at a time); null — nothing. */
    val planAction: PlanAction? = null,
    /** Why the last action on [plan] did not go through; null — it did, or nothing was tried. */
    val planProblem: PlanProblem? = null,
) {
    /** The server took it and is still working on it. */
    val isRunning: Boolean get() = upload == AgentUpload.Accepted && turn?.status?.isActive != false

    /** Nothing more to wait for from the server: the turn ended and its plan card (if any) is here. */
    val isSettled: Boolean
        get() = upload != AgentUpload.Accepted || (turn != null && !turn.status.isActive && (turn.planId == null || plan?.id == turn.planId))
}

/** The commands of this sign-in, oldest first. */
data class AgentConversation(val exchanges: List<AgentExchange> = emptyList()) {
    val last: AgentExchange? get() = exchanges.lastOrNull()
}

/** What the master does with a plan card (plan 1.6.3, architecture 8.15). */
enum class PlanAction {
    /** A choice, a switch, a text, a client off the list: PATCH …/items/{seq}. */
    Edit,
    Confirm,
    Reject,

    /** «Відмінити» / «Відкотити»: POST …/undo. */
    Undo,
}

/** Why an action on a plan did not go through. Nothing changed in the schedule in any of these cases. */
sealed interface PlanProblem {
    /**
     * 409 `plan_stale`: the plan changed since its card was shown (another device, the time was just taken by a client,
     * the plan closed). The fresh card is shown in place of the old one — check it and confirm again. [detail] — the
     * server's words for the master.
     */
    data class Changed(val detail: String?) : PlanProblem

    /** 409 `plan_expired`: the 15 minutes to confirm are over; the command has to be given again. */
    data object Expired : PlanProblem

    /** 422: the server did not take it — an item still needs a choice, a text is too long; [message] says what. */
    data class Refused(val message: String?) : PlanProblem

    /**
     * 409 `undo_conflict`: nothing was put back — not the last plan, more than 24 hours, changed since ([detail]);
     * [card] — the undo plan with an explanation for every item, if the server made one.
     */
    data class UndoRefused(val detail: String?, val card: AgentCard?) : PlanProblem

    /** No connection, a server error: [action] did not reach the server or its answer was lost. */
    data class Failed(val action: PlanAction, val error: ApiError) : PlanProblem
}

/** A plan confirmed on this device a moment ago: the snackbar «Відмінити» (architecture 8.5.6) offers to put it back. */
data class PlanExecution(val clientTurnId: String, val planId: String, val title: String?)

/**
 * The master's commands to the assistant (architecture 8.5.1, 10.5; plans 1.6.1, 1.6.2). Lives as long as the process,
 * so a command keeps going when the assistant sheet is closed or another tab is open.
 *
 * - A command goes to POST /agent/turns with a new `client_turn_id` (UUIDv7). A broken connection or a 5xx is retried
 *   [UPLOAD_RETRIES] times with the same id; the server answers a repeated id with the same turn, never a second one.
 * - There is no offline queue of commands (architecture 10.5): a command run later could do the wrong thing when the
 *   schedule has changed. A recording that could not be sent stays on the device for 10 minutes with «Повторити».
 * - The turn's progress comes as events of the realtime stream ([AgentEvents]); events of turns this conversation does
 *   not follow are dropped. The stream is not the source of truth: a turn that is quiet for [POLL_MS] is read with
 *   GET /agent/turns/{id}, and so is every unfinished turn when the app returns to the foreground, the network comes
 *   back or the stream opens again after a break — minimising the app in the middle of a turn loses nothing. A plan's
 *   card comes with `turn.plan` or GET /agent/plans/{id}.
 * - The commands of the last [RESTORE_WINDOW] are kept on the device ([AgentConversationStore]): when Android closed the
 *   app in the background, the conversation comes back and its turns are read again.
 * - A new sign-in starts an empty conversation; recordings of the previous one are deleted.
 * - A plan's card is changed, confirmed, rejected and put back here too (plan 1.6.3): one action at a time per plan
 *   ([AgentExchange.planAction]), the answer replaces the card, a refusal is [AgentExchange.planProblem]. Nothing in
 *   the schedule changes before «Підтвердити».
 */
interface AgentRepository {
    val conversation: StateFlow<AgentConversation>

    /** Sends a new command; returns its `client_turn_id`. */
    fun send(command: AgentCommand): String

    /** «Повторити» a command that could not be sent: the same `client_turn_id`, the same recording. */
    fun retry(clientTurnId: String)

    /** «Скасувати» a running turn (POST /agent/turns/{id}/cancel): it gives no result; a finished one stays. */
    fun cancel(clientTurnId: String)

    /** Forgets the commands of this conversation (their recordings too). */
    fun clear()

    /** Plans this device has just confirmed and executed (plan 1.6.3): the snackbar «Відмінити» for 10 s. */
    val executions: Flow<PlanExecution>

    /**
     * One change of an item of the command's open plan (a choice, another time, a switch, a text, a client off the
     * list): PATCH with the version of the card the master sees. The answer is the next card; a plan changed meanwhile
     * comes back with its fresh card and [PlanProblem.Changed].
     */
    fun editPlan(clientTurnId: String, seq: Int, edit: PlanEdit)

    /**
     * «Підтвердити» the command's open plan: its version and its switched-on items, a new `Idempotency-Key` (the same
     * one for the [UPLOAD_RETRIES] retries after a broken connection — the server never runs a plan twice). Executed —
     * the card of the result and an [executions] item; changed since the card was shown — nothing done, the fresh card
     * with [PlanProblem.Changed] to be confirmed again.
     */
    fun confirmPlan(clientTurnId: String)

    /** «Відхилити»: nothing changes, the plan becomes `rejected`. */
    fun rejectPlan(clientTurnId: String)

    /**
     * «Відмінити» (snackbar) or «Відкотити» (the card) of the command's executed plan: the server puts back at once
     * what it did, or refuses with [PlanProblem.UndoRefused] and changes nothing.
     */
    fun undoPlan(clientTurnId: String)

    companion object {
        const val UPLOAD_RETRIES = 3

        /** A running turn without events for this long is asked with GET. */
        const val POLL_MS = 3_000L

        /** How long the commands of a conversation come back after Android closed the app (a plan lives 15 min, 8.15). */
        val RESTORE_WINDOW: Duration = Duration.ofMinutes(15)
    }
}

@Singleton
internal class DefaultAgentRepository @Inject constructor(
    private val network: AgentNetworkDataSource,
    private val recordings: VoiceRecordings,
    private val sessions: SessionRepository,
    private val events: AgentEvents,
    private val refreshes: RefreshCoordinator,
    private val store: AgentConversationStore,
    private val clock: Clock,
    @ApplicationScope private val scope: CoroutineScope,
) : AgentRepository {

    private val _conversation = MutableStateFlow(AgentConversation())
    override val conversation: StateFlow<AgentConversation> = _conversation.asStateFlow()

    /** Running uploads and turn watchers by `client_turn_id`; touched from the main thread and from themselves. */
    private val uploads = ConcurrentHashMap<String, Job>()
    private val watchers = ConcurrentHashMap<String, Job>()

    /** Events seen per turn id: a watcher asks the server only about a turn that went quiet. */
    private val news = ConcurrentHashMap<String, AtomicLong>()

    /** Events of turns whose 202 has not come yet: the queue worker can be faster than the answer to the phone. */
    private val early = ArrayDeque<Pair<Long, AgentEvent.OfTurn>>()

    private val saving = Mutex()

    private val _executions = MutableSharedFlow<PlanExecution>(extraBufferCapacity = EXECUTIONS_BUFFER)
    override val executions: Flow<PlanExecution> = _executions.asSharedFlow()

    @Volatile
    private var owner: String? = null

    init {
        scope.launch { sessions.session.map { it?.key }.distinctUntilChanged().collect(::onSession) }
        scope.launch { events.events.collect(::onEvent) }
        // Back to the foreground, the network back, the stream opened again: whatever came meanwhile is read again.
        scope.launch { refreshes.signals.collect { if (it.scope == RefreshScope.Everything) refreshUnsettled() } }
        scope.launch { recordings.purgeExpired(clock.instant()) }
    }

    override fun send(command: AgentCommand): String {
        val clientTurnId = Uuid7.next(clock.millis()).toString()
        val exchange = AgentExchange(clientTurnId, command, clock.instant(), AgentUpload.Sending(attempt = 1))
        _conversation.update { it.copy(exchanges = (it.exchanges + exchange).takeLast(MAX_EXCHANGES)) }
        persist()
        upload(clientTurnId)
        return clientTurnId
    }

    override fun retry(clientTurnId: String) {
        val exchange = find(clientTurnId) ?: return
        val canRetry = when (val upload = exchange.upload) {
            is AgentUpload.Failed -> upload.canRetry
            is AgentUpload.Interrupted -> upload.canRetry
            else -> false
        }
        if (!canRetry) return
        if (!exchange.stillOnDevice()) {
            // Older than 10 minutes: the recording is gone, the command has to be said again.
            change(clientTurnId) {
                it.copy(
                    upload = when (val upload = it.upload) {
                        is AgentUpload.Failed -> upload.copy(canRetry = false)
                        else -> AgentUpload.Interrupted(canRetry = false)
                    },
                )
            }
            return
        }
        change(clientTurnId) { it.copy(upload = AgentUpload.Sending(attempt = 1)) }
        upload(clientTurnId)
    }

    override fun cancel(clientTurnId: String) {
        val exchange = find(clientTurnId)?.takeIf { it.isRunning } ?: return
        val turnId = exchange.turn?.id ?: return
        scope.launch {
            // A failure leaves the turn as it is: the watcher keeps asking, and the server ends it anyway.
            (network.cancelTurn(turnId) as? ApiResult.Success)?.let { result -> change(clientTurnId) { it.withServerTurn(result.value) } }
        }
    }

    override fun clear() {
        stopAll()
        _conversation.value = AgentConversation()
        recordings.clear()
        persist()
    }

    override fun editPlan(clientTurnId: String, seq: Int, edit: PlanEdit) {
        val plan = startPlanAction(clientTurnId, PlanAction.Edit) { it.isOpen } ?: return
        scope.launch {
            when (val result = network.editPlanItem(plan.id, seq, plan.version, edit)) {
                is ApiResult.Success -> change(clientTurnId) { it.withPlan(result.value).copy(planAction = null, planProblem = null) }
                is ApiResult.Failure -> onPlanFailure(clientTurnId, plan, PlanAction.Edit, result.error)
            }
        }
    }

    override fun confirmPlan(clientTurnId: String) {
        val plan = startPlanAction(clientTurnId, PlanAction.Confirm) { it.isOpen } ?: return
        // Exactly what the card shows switched on; the server checks it against the version.
        val seqs = plan.card.items.filter { it.enabled }.map { it.seq }.takeIf { it.isNotEmpty() }
        val key = UUID.randomUUID().toString()
        scope.launch {
            var attempt = 1
            while (true) {
                when (val result = network.confirmPlan(plan.id, plan.version, seqs, key)) {
                    is ApiResult.Success -> {
                        val done = result.value
                        change(clientTurnId) { it.withPlan(done).copy(planAction = null, planProblem = null) }
                        if (done.isExecuted) _executions.tryEmit(PlanExecution(clientTurnId, done.id, done.card.title))
                        break
                    }
                    is ApiResult.Failure -> {
                        if (result.error.isTransient() && attempt <= AgentRepository.UPLOAD_RETRIES) {
                            delay(RETRY_PAUSE_MS shl (attempt - 1))
                            attempt++
                            continue
                        }
                        onPlanFailure(clientTurnId, plan, PlanAction.Confirm, result.error)
                        break
                    }
                }
            }
        }
    }

    override fun rejectPlan(clientTurnId: String) {
        val plan = startPlanAction(clientTurnId, PlanAction.Reject) { it.isOpen } ?: return
        scope.launch {
            when (val result = network.rejectPlan(plan.id)) {
                is ApiResult.Success -> change(clientTurnId) { it.withPlan(result.value).copy(planAction = null, planProblem = null) }
                is ApiResult.Failure -> onPlanFailure(clientTurnId, plan, PlanAction.Reject, result.error)
            }
        }
    }

    override fun undoPlan(clientTurnId: String) {
        val plan = startPlanAction(clientTurnId, PlanAction.Undo) { it.isExecuted && it.card.origin != AgentCard.ORIGIN_UNDO } ?: return
        scope.launch {
            when (val result = network.undoPlan(plan.id)) {
                is ApiResult.Success -> {
                    // The answer is the undo plan; the plan put back is `reverted` now, and no event says so.
                    val reverted = (network.plan(plan.id) as? ApiResult.Success)?.value
                        ?: plan.copy(status = AgentPlan.REVERTED, card = plan.card.copy(status = AgentPlan.REVERTED))
                    change(clientTurnId) { it.withPlan(reverted).copy(planAction = null, planProblem = null) }
                }
                is ApiResult.Failure -> onPlanFailure(clientTurnId, plan, PlanAction.Undo, result.error)
            }
        }
    }

    /**
     * Marks [action] as running on the exchange's plan if nothing else runs there and [allowed] holds; returns the
     * plan as the master saw it.
     */
    private fun startPlanAction(clientTurnId: String, action: PlanAction, allowed: (AgentPlan) -> Boolean): AgentPlan? {
        var started: AgentPlan? = null
        _conversation.update { conversation ->
            conversation.copy(
                exchanges = conversation.exchanges.map { exchange ->
                    val plan = exchange.plan
                    if (exchange.clientTurnId == clientTurnId && plan != null && exchange.planAction == null && allowed(plan)) {
                        started = plan
                        exchange.copy(planAction = action, planProblem = null)
                    } else {
                        exchange
                    }
                },
            )
        }
        return started
    }

    private suspend fun onPlanFailure(clientTurnId: String, plan: AgentPlan, action: PlanAction, error: ApiError) {
        val problem = error.problem
        // The card of 409 is this plan's fresh state — except for undo, where it is the undo plan that explains.
        val fresh = error.agentPlan?.takeIf { it.id == plan.id }
        val outcome: PlanProblem = when {
            error.problemCode == ProblemCode.PLAN_STALE -> PlanProblem.Changed(problem?.detail)
            error.problemCode == ProblemCode.PLAN_EXPIRED -> PlanProblem.Expired
            error.problemCode == ProblemCode.UNDO_CONFLICT -> PlanProblem.UndoRefused(problem?.detail, error.agentPlanCard?.takeIf { it.planId != plan.id })
            error is ApiError.Http && error.status == HTTP_UNPROCESSABLE ->
                PlanProblem.Refused(problem?.fieldErrors?.values?.flatten()?.firstOrNull() ?: problem?.detail)
            else -> PlanProblem.Failed(action, error)
        }
        change(clientTurnId) { exchange ->
            val withCard = if (fresh != null) exchange.withPlan(fresh) else exchange
            withCard.copy(planAction = null, planProblem = outcome)
        }
        // Without a fresh card in the answer the card on screen may be old: read it again.
        if (fresh == null && outcome !is PlanProblem.Failed) refreshPlan(clientTurnId, plan.id)
    }

    /** GET /agent/plans/{id}: the plan as it is on the server now. */
    private suspend fun refreshPlan(clientTurnId: String, planId: String) {
        (network.plan(planId) as? ApiResult.Success)?.let { result -> change(clientTurnId) { it.withPlan(result.value) } }
    }

    /**
     * A new plan closes the open plans of the same assistant session on the server (`superseded`, no event): the
     * other open cards of the conversation are read again, so they do not offer a confirmation that cannot work.
     */
    private fun refreshOtherOpenPlans(clientTurnId: String) {
        _conversation.value.exchanges
            .filter { it.clientTurnId != clientTurnId && it.plan?.isOpen == true && it.planAction == null }
            .forEach { exchange -> scope.launch { exchange.plan?.id?.let { refreshPlan(exchange.clientTurnId, it) } } }
    }

    private fun stopAll() {
        uploads.values.forEach(Job::cancel)
        uploads.clear()
        watchers.values.forEach(Job::cancel)
        watchers.clear()
        synchronized(early) { early.clear() }
    }

    private fun upload(clientTurnId: String) {
        uploads.remove(clientTurnId)?.cancel()
        uploads[clientTurnId] = scope.launch {
            val command = find(clientTurnId)?.command ?: return@launch
            val request = NewAgentTurn(clientTurnId, command, OffsetDateTime.now(clock))
            var attempt = 1
            while (true) {
                change(clientTurnId) { it.copy(upload = AgentUpload.Sending(attempt)) }
                when (val result = network.startTurn(request)) {
                    is ApiResult.Success -> {
                        onAccepted(clientTurnId, result.value)
                        // The server keeps the audio now; the device copy is not needed any more.
                        (command as? AgentCommand.Voice)?.let { recordings.delete(it.audio.file) }
                        break
                    }
                    is ApiResult.Failure -> {
                        val transient = result.error.isTransient()
                        if (transient && attempt <= AgentRepository.UPLOAD_RETRIES) {
                            delay(RETRY_PAUSE_MS shl (attempt - 1))
                            attempt++
                            continue
                        }
                        change(clientTurnId) { it.copy(upload = AgentUpload.Failed(result.error, canRetry = transient)) }
                        persist()
                        break
                    }
                }
            }
            currentCoroutineContext()[Job]?.let { uploads.remove(clientTurnId, it) }
        }
    }

    private fun onAccepted(clientTurnId: String, turn: AgentTurn) {
        change(clientTurnId) { it.copy(upload = AgentUpload.Accepted).withServerTurn(turn) }
        persist()
        // Events that came before this answer.
        val waiting = synchronized(early) {
            early.filter { it.second.turnId == turn.id }.also { early.removeAll { e -> e.second.turnId == turn.id } }
        }
        waiting.forEach { onEvent(it.second) }
        watch(clientTurnId)
        // A new command cancels an older running turn without a plan on the server (8.5.1): ask about the older ones.
        _conversation.value.exchanges.filter { it.clientTurnId != clientTurnId && it.isRunning }.forEach { watch(it.clientTurnId, now = true) }
    }

    private fun onEvent(event: AgentEvent) {
        when (event) {
            is AgentEvent.OfTurn -> {
                val exchange = _conversation.value.exchanges.firstOrNull { it.turn?.id == event.turnId }
                if (exchange == null) {
                    remember(event)
                    return
                }
                news.getOrPut(event.turnId) { AtomicLong() }.incrementAndGet()
                change(exchange.clientTurnId) { it.with(event) }
                if (event is AgentEvent.Plan) refreshOtherOpenPlans(exchange.clientTurnId)
            }
            is AgentEvent.PlanChanged -> _conversation.update { conversation ->
                conversation.copy(
                    exchanges = conversation.exchanges.map { exchange ->
                        if (exchange.plan?.id == event.planId || exchange.turn?.planId == event.planId) exchange.withPlanCard(event) else exchange
                    },
                )
            }
        }
    }

    /** An event of a turn not known yet: kept a minute for its 202, then dropped (another device, an old turn). */
    private fun remember(event: AgentEvent.OfTurn) {
        val now = clock.millis()
        synchronized(early) {
            early.removeAll { now - it.first > EARLY_KEEP_MS }
            if (early.size >= EARLY_MAX) early.removeFirst()
            early.addLast(now to event)
        }
    }

    /** Follows a turn until it settles: asks the server whenever it goes quiet for [AgentRepository.POLL_MS]. */
    private fun watch(clientTurnId: String, now: Boolean = false) {
        if (watchers[clientTurnId]?.isActive == true) {
            if (now) scope.launch { refresh(clientTurnId) }
            return
        }
        watchers[clientTurnId] = scope.launch {
            if (now) refresh(clientTurnId)
            repeat(MAX_POLLS) {
                val exchange = find(clientTurnId) ?: return@launch
                if (exchange.isSettled) return@launch
                val turnId = exchange.turn?.id ?: return@launch
                val seen = news[turnId]?.get() ?: 0
                delay(AgentRepository.POLL_MS)
                val quiet = (news[turnId]?.get() ?: 0) == seen
                val waitsForCard = find(clientTurnId)?.let { it.turn?.status?.isActive == false && !it.isSettled } == true
                if (quiet || waitsForCard) refresh(clientTurnId)
            }
            currentCoroutineContext()[Job]?.let { watchers.remove(clientTurnId, it) }
        }
    }

    private fun refreshUnsettled() {
        _conversation.value.exchanges.filter { !it.isSettled }.forEach { watch(it.clientTurnId, now = true) }
    }

    /** GET /agent/turns/{id} and, for a plan without its card, GET /agent/plans/{id}. */
    private suspend fun refresh(clientTurnId: String) {
        val exchange = find(clientTurnId) ?: return
        val turnId = exchange.turn?.id ?: return
        if (exchange.turn.status.isActive) {
            when (val result = network.turn(turnId)) {
                is ApiResult.Success -> change(clientTurnId) { it.withServerTurn(result.value) }
                // Gone (another account's data, cleared): nothing more will come.
                is ApiResult.Failure -> if ((result.error as? ApiError.Http)?.status == HTTP_NOT_FOUND) {
                    change(clientTurnId) { it.copy(turn = it.turn?.copy(status = AgentTurnStatus.Failed, error = AgentTurnError(NOT_FOUND, null))) }
                }
            }
        }
        val planId = find(clientTurnId)?.turn?.planId ?: return
        if (find(clientTurnId)?.plan?.id == planId) return
        (network.plan(planId) as? ApiResult.Success)?.let { result ->
            change(clientTurnId) { if (it.turn?.planId == planId) it.withPlan(result.value) else it }
            refreshOtherOpenPlans(clientTurnId)
        }
    }

    private suspend fun onSession(key: String?) {
        val previous = owner
        owner = key
        // Another sign-in (or sign-out): nothing of the previous account stays on screen or on the device.
        if (previous != null && previous != key) {
            stopAll()
            _conversation.value = AgentConversation()
            recordings.clear()
        }
        if (key != null && _conversation.value.exchanges.isEmpty()) restore(key)
    }

    /** The commands of the last minutes after Android closed the app; their turns are read again. */
    private suspend fun restore(key: String) {
        val stored = store.read()
        if (stored.owner != key) return
        val now = clock.instant()
        val restored = stored.exchanges.mapNotNull { it.toExchange(now) }
        if (restored.isEmpty()) return
        var applied = false
        _conversation.update { current ->
            if (current.exchanges.isEmpty()) {
                applied = true
                AgentConversation(restored)
            } else {
                current
            }
        }
        if (applied) restored.filter { it.turn != null }.forEach { watch(it.clientTurnId, now = true) }
    }

    private fun StoredAgentExchange.toExchange(now: Instant): AgentExchange? {
        val created = try {
            Instant.parse(createdAt)
        } catch (_: DateTimeParseException) {
            return null
        }
        if (created.plus(AgentRepository.RESTORE_WINDOW).isBefore(now)) return null
        val context = AgentContext(screen, date?.let { runCatching { LocalDate.parse(it) }.getOrNull() }, appointmentId, clientId, staffId)
        val input = AgentInput.fromApi(input)
        val audio = audioPath
        val typed = text
        val command = when {
            audio != null -> AgentCommand.Voice(RecordedAudio(File(audio), audioDurationMs ?: 0), context)
            typed != null -> AgentCommand.Text(typed, context, input, correctsTurnId)
            else -> return null
        }
        val turnId = turnId
        return if (turnId != null) {
            AgentExchange(clientTurnId, command, created, AgentUpload.Accepted, AgentTurn(turnId, clientTurnId, AgentTurnStatus.Queued, input))
        } else {
            val kept = command !is AgentCommand.Voice || recordings.isKept(command.audio.file, now)
            AgentExchange(clientTurnId, command, created, AgentUpload.Interrupted(canRetry = kept))
        }
    }

    /** The conversation as it is now; the last write always carries the latest state. */
    private fun persist() {
        scope.launch {
            saving.withLock { store.save(_conversation.value.toStored(owner)) }
        }
    }

    private fun AgentConversation.toStored(owner: String?) = StoredAgentConversation(
        owner = owner,
        exchanges = exchanges.map { exchange ->
            val command = exchange.command
            StoredAgentExchange(
                clientTurnId = exchange.clientTurnId,
                createdAt = exchange.createdAt.toString(),
                input = command.input.apiValue,
                turnId = exchange.turn?.id,
                text = (command as? AgentCommand.Text)?.text,
                audioPath = (command as? AgentCommand.Voice)?.audio?.file?.absolutePath,
                audioDurationMs = (command as? AgentCommand.Voice)?.audio?.durationMs,
                correctsTurnId = (command as? AgentCommand.Text)?.correctsTurnId,
                screen = command.context.screen,
                date = command.context.date?.toString(),
                appointmentId = command.context.appointmentId,
                clientId = command.context.clientId,
                staffId = command.context.staffId,
            )
        },
    )

    private fun AgentExchange.stillOnDevice(): Boolean = when (val command = command) {
        is AgentCommand.Voice -> recordings.isKept(command.audio.file, clock.instant())
        is AgentCommand.Text -> true
    }

    private fun find(clientTurnId: String): AgentExchange? = _conversation.value.exchanges.firstOrNull { it.clientTurnId == clientTurnId }

    private fun change(clientTurnId: String, transform: (AgentExchange) -> AgentExchange) {
        _conversation.update { conversation ->
            conversation.copy(exchanges = conversation.exchanges.map { if (it.clientTurnId == clientTurnId) transform(it) else it })
        }
    }

    private companion object {
        /** 1, 2, 4 s between the attempts of one upload. */
        const val RETRY_PAUSE_MS = 1_000L

        /** The watcher gives up after about ten minutes (the server ends a turn within 70 s); signals start it again. */
        const val MAX_POLLS = 200
        const val EARLY_KEEP_MS = 60_000L
        const val EARLY_MAX = 64
        const val MAX_EXCHANGES = 20
        const val HTTP_NOT_FOUND = 404
        const val HTTP_UNPROCESSABLE = 422
        const val NOT_FOUND = "not_found"
        const val EXECUTIONS_BUFFER = 4
    }
}

/**
 * The server's description of the turn wins, but it never takes a finished turn back to running: an event may have
 * come in while the answer to GET was on its way.
 */
internal fun AgentExchange.withServerTurn(server: AgentTurn): AgentExchange {
    val current = turn
    if (current != null && !current.status.isActive && server.status.isActive) return this
    return copy(turn = server, progress = if (server.status.isActive) progress else null)
}

/** One event of the stream on top of what is known; a finished turn takes no more progress. */
internal fun AgentExchange.with(event: AgentEvent.OfTurn): AgentExchange {
    val turn = turn ?: return this
    val finished = !turn.status.isActive
    return when (event) {
        is AgentEvent.Accepted -> if (finished) this else copy(turn = turn.copy(status = event.status))
        is AgentEvent.Transcript -> copy(turn = turn.copy(transcript = event.text))
        is AgentEvent.Status -> if (finished) this else copy(progress = event.text)
        is AgentEvent.Message -> copy(turn = turn.copy(message = event.text))
        is AgentEvent.Answer -> copy(turn = turn.copy(answer = event.card))
        is AgentEvent.Plan -> copy(turn = turn.copy(planId = event.plan.id), plan = event.plan)
        is AgentEvent.Clarification -> copy(turn = turn.copy(clarification = event.clarification))
        is AgentEvent.Completed -> if (finished) this else copy(turn = turn.copy(status = AgentTurnStatus.Completed), progress = null)
        is AgentEvent.Failed -> if (finished) this else copy(turn = turn.copy(status = AgentTurnStatus.Failed, error = event.error), progress = null)
    }
}

/** `plan.updated` / `plan.executed`: the card of another moment (an edit, a confirmation on another device). */
internal fun AgentExchange.withPlanCard(event: AgentEvent.PlanChanged): AgentExchange {
    val known = plan
    val version = event.card.version ?: known?.version ?: 1
    return withPlan(AgentPlan(event.planId, event.card.status ?: known?.status.orEmpty(), version, event.card))
}

/**
 * The plan as an answer or an event described it — unless what is known is newer (answers and events cross: a late
 * `plan.updated` never takes a confirmed plan back to «waits for confirmation»). Another plan's card is ignored.
 */
internal fun AgentExchange.withPlan(next: AgentPlan): AgentExchange {
    val known = plan
    if (known != null && known.id != next.id) return this
    if (known == null && turn?.planId != null && turn.planId != next.id) return this
    return if (next.isNotOlderThan(known)) copy(plan = next) else this
}

/** A broken connection or a server error: the same command may get through a moment later. */
internal fun ApiError.isTransient(): Boolean = when (this) {
    is ApiError.Network -> true
    is ApiError.Http -> status >= 500
    is ApiError.Unauthorized, is ApiError.UpdateRequired, is ApiError.RateLimited, is ApiError.Unexpected -> false
}
