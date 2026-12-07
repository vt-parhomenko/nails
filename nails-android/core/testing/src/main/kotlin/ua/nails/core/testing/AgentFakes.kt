package ua.nails.core.testing

import java.time.Instant
import java.util.Locale
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import ua.nails.core.data.agent.AgentConversation
import ua.nails.core.data.agent.AgentExchange
import ua.nails.core.data.agent.AgentRepository
import ua.nails.core.data.agent.AgentUpload
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentTurn
import ua.nails.core.model.AgentTurnStatus

/**
 * The assistant's commands without a server: [send] records the command and leaves it `Sending`; a test moves it on
 * with [accept], [fail] or [update].
 */
class FakeAgentRepository : AgentRepository {
    private val state = MutableStateFlow(AgentConversation())
    override val conversation: StateFlow<AgentConversation> = state

    val sent = mutableListOf<AgentCommand>()
    val retried = mutableListOf<String>()
    val cancelled = mutableListOf<String>()
    var cleared = 0
        private set
    private var counter = 0

    override fun send(command: AgentCommand): String {
        sent += command
        val id = String.format(Locale.ROOT, "01900000-0000-7000-8000-%012d", ++counter)
        state.update { it.copy(exchanges = it.exchanges + AgentExchange(id, command, Instant.parse("2026-12-07T08:00:00Z"), AgentUpload.Sending(1))) }
        return id
    }

    override fun retry(clientTurnId: String) {
        retried += clientTurnId
        update(clientTurnId) { it.copy(upload = AgentUpload.Sending(1)) }
    }

    override fun cancel(clientTurnId: String) {
        cancelled += clientTurnId
        update(clientTurnId) { it.copy(turn = it.turn?.copy(status = AgentTurnStatus.Cancelled), progress = null) }
    }

    override fun clear() {
        cleared++
        state.value = AgentConversation()
    }

    /** The server took the command: the turn `queued` (or [status]). */
    fun accept(clientTurnId: String, status: AgentTurnStatus = AgentTurnStatus.Queued, transform: (AgentTurn) -> AgentTurn = { it }) =
        update(clientTurnId) { exchange ->
            val turn = AgentTurn(
                id = "turn-$clientTurnId",
                clientTurnId = clientTurnId,
                status = status,
                input = exchange.command.input,
            )
            exchange.copy(upload = AgentUpload.Accepted, turn = transform(turn))
        }

    fun fail(clientTurnId: String, upload: AgentUpload.Failed) = update(clientTurnId) { it.copy(upload = upload) }

    fun update(clientTurnId: String, transform: (AgentExchange) -> AgentExchange) = state.update { conversation ->
        conversation.copy(exchanges = conversation.exchanges.map { if (it.clientTurnId == clientTurnId) transform(it) else it })
    }

    val lastId: String get() = state.value.exchanges.last().clientTurnId
}
