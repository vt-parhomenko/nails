package ua.nails.core.data.agent

import java.time.Clock
import java.time.Instant
import java.time.OffsetDateTime
import java.util.concurrent.ConcurrentHashMap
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
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import ua.nails.core.data.ApplicationScope
import ua.nails.core.data.SessionRepository
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentTurn
import ua.nails.core.model.NewAgentTurn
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
}

/** One command of the master and what became of it. */
data class AgentExchange(
    /** `client_turn_id` (UUIDv7): the same for every retry, so the server never runs a command twice. */
    val clientTurnId: String,
    val command: AgentCommand,
    val createdAt: Instant,
    val upload: AgentUpload,
    /** The turn as the server last described it; null until it took the command. */
    val turn: AgentTurn? = null,
)

/** The commands of this sign-in, oldest first. */
data class AgentConversation(val exchanges: List<AgentExchange> = emptyList()) {
    val last: AgentExchange? get() = exchanges.lastOrNull()
}

/**
 * The master's commands to the assistant (architecture 8.5.1, 10.5; plan 1.6.1). Lives as long as the process, so a
 * command keeps going when the assistant sheet is closed or another tab is open.
 *
 * - A command goes to POST /agent/turns with a new `client_turn_id` (UUIDv7). A broken connection or a 5xx is retried
 *   [UPLOAD_RETRIES] times with the same id; the server answers a repeated id with the same turn, never a second one.
 * - There is no offline queue of commands (architecture 10.5): a command run later could do the wrong thing when the
 *   schedule has changed. A recording that could not be sent stays on the device for 10 minutes with «Повторити».
 * - A new sign-in starts an empty conversation; recordings of the previous one are deleted.
 */
interface AgentRepository {
    val conversation: StateFlow<AgentConversation>

    /** Sends a new command; returns its `client_turn_id`. */
    fun send(command: AgentCommand): String

    /** «Повторити» a command that could not be sent: the same `client_turn_id`, the same recording. */
    fun retry(clientTurnId: String)

    /** Forgets the commands of this conversation (their recordings too). */
    fun clear()

    companion object {
        const val UPLOAD_RETRIES = 3
    }
}

@Singleton
internal class DefaultAgentRepository @Inject constructor(
    private val network: AgentNetworkDataSource,
    private val recordings: VoiceRecordings,
    private val sessions: SessionRepository,
    private val clock: Clock,
    @ApplicationScope private val scope: CoroutineScope,
) : AgentRepository {

    private val _conversation = MutableStateFlow(AgentConversation())
    override val conversation: StateFlow<AgentConversation> = _conversation.asStateFlow()

    /** Running uploads by `client_turn_id`; touched from the main thread and from the uploads themselves. */
    private val uploads = ConcurrentHashMap<String, Job>()

    init {
        scope.launch {
            // Another sign-in (or sign-out): nothing of the previous account stays on screen or on the device.
            sessions.session.map { it?.key }.distinctUntilChanged().drop(1).collect { clear() }
        }
        scope.launch { recordings.purgeExpired(clock.instant()) }
    }

    override fun send(command: AgentCommand): String {
        val clientTurnId = Uuid7.next(clock.millis()).toString()
        val exchange = AgentExchange(clientTurnId, command, clock.instant(), AgentUpload.Sending(attempt = 1))
        _conversation.update { it.copy(exchanges = it.exchanges + exchange) }
        upload(clientTurnId)
        return clientTurnId
    }

    override fun retry(clientTurnId: String) {
        val exchange = find(clientTurnId) ?: return
        val failed = exchange.upload as? AgentUpload.Failed ?: return
        if (!failed.canRetry) return
        if (!exchange.stillOnDevice()) {
            // Older than 10 minutes: the recording is gone, the command has to be said again.
            change(clientTurnId) { it.copy(upload = failed.copy(canRetry = false)) }
            return
        }
        change(clientTurnId) { it.copy(upload = AgentUpload.Sending(attempt = 1)) }
        upload(clientTurnId)
    }

    override fun clear() {
        uploads.values.forEach(Job::cancel)
        uploads.clear()
        _conversation.value = AgentConversation()
        recordings.clear()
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
                        change(clientTurnId) { it.copy(upload = AgentUpload.Accepted, turn = result.value) }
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
                        break
                    }
                }
            }
            currentCoroutineContext()[Job]?.let { uploads.remove(clientTurnId, it) }
        }
    }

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
    }
}

/** A broken connection or a server error: the same command may get through a moment later. */
internal fun ApiError.isTransient(): Boolean = when (this) {
    is ApiError.Network -> true
    is ApiError.Http -> status >= 500
    is ApiError.Unauthorized, is ApiError.UpdateRequired, is ApiError.RateLimited, is ApiError.Unexpected -> false
}
