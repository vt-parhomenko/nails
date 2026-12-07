package ua.nails.core.data.agent

import java.io.File
import java.time.Clock
import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.format.DateTimeParseException
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.atomic.AtomicLong
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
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
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentContext
import ua.nails.core.model.AgentEvent
import ua.nails.core.model.AgentInput
import ua.nails.core.model.AgentPlan
import ua.nails.core.model.AgentTurn
import ua.nails.core.model.AgentTurnError
import ua.nails.core.model.AgentTurnStatus
import ua.nails.core.model.NewAgentTurn
import ua.nails.core.model.RecordedAudio
import ua.nails.core.model.Uuid7
import ua.nails.core.network.AgentNetworkDataSource
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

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
            change(clientTurnId) { if (it.turn?.planId == planId) it.copy(plan = result.value) else it }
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
        const val NOT_FOUND = "not_found"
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
    if (known != null && known.version > version) return this
    return copy(plan = AgentPlan(event.planId, event.card.status ?: known?.status.orEmpty(), version, event.card))
}

/** A broken connection or a server error: the same command may get through a moment later. */
internal fun ApiError.isTransient(): Boolean = when (this) {
    is ApiError.Network -> true
    is ApiError.Http -> status >= 500
    is ApiError.Unauthorized, is ApiError.UpdateRequired, is ApiError.RateLimited, is ApiError.Unexpected -> false
}
