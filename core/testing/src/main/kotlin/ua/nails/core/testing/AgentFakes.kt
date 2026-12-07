package ua.nails.core.testing

import java.time.Instant
import java.util.Locale
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import ua.nails.core.data.agent.AgentConversation
import ua.nails.core.data.agent.AgentExchange
import ua.nails.core.data.agent.AgentRepository
import ua.nails.core.data.agent.AgentUpload
import ua.nails.core.data.agent.PlanAction
import ua.nails.core.data.agent.PlanExecution
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentPlan
import ua.nails.core.model.AgentTurn
import ua.nails.core.model.AgentTurnStatus
import ua.nails.core.model.PlanEdit

/**
 * The assistant's commands without a server: [send] records the command and leaves it `Sending`; a test moves it on
 * with [accept], [fail] or [update]. Plan actions are recorded and mark the plan busy ([AgentExchange.planAction]); a
 * test answers them with [update] (and [execute] for the snackbar).
 */
class FakeAgentRepository : AgentRepository {
    private val state = MutableStateFlow(AgentConversation())
    override val conversation: StateFlow<AgentConversation> = state

    val sent = mutableListOf<AgentCommand>()
    val retried = mutableListOf<String>()
    val cancelled = mutableListOf<String>()

    /** Plan actions as they were asked: `edit 1 Select(client, c2)`, `confirm`, `reject`, `undo` with the command's id. */
    val planCalls = mutableListOf<String>()
    val edits = mutableListOf<Pair<Int, PlanEdit>>()

    private val _executions = MutableSharedFlow<PlanExecution>(extraBufferCapacity = 4)
    override val executions: Flow<PlanExecution> = _executions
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

    override fun editPlan(clientTurnId: String, seq: Int, edit: PlanEdit) {
        planCalls += "edit $clientTurnId"
        edits += seq to edit
        update(clientTurnId) { it.copy(planAction = PlanAction.Edit, planProblem = null) }
    }

    override fun confirmPlan(clientTurnId: String) {
        planCalls += "confirm $clientTurnId"
        update(clientTurnId) { it.copy(planAction = PlanAction.Confirm, planProblem = null) }
    }

    override fun rejectPlan(clientTurnId: String) {
        planCalls += "reject $clientTurnId"
        update(clientTurnId) { it.copy(planAction = PlanAction.Reject, planProblem = null) }
    }

    override fun undoPlan(clientTurnId: String) {
        planCalls += "undo $clientTurnId"
        update(clientTurnId) { it.copy(planAction = PlanAction.Undo, planProblem = null) }
    }

    /** The plan of [clientTurnId] executed on this device: its card and the snackbar «Відмінити». */
    fun execute(clientTurnId: String, plan: AgentPlan) {
        update(clientTurnId) { it.copy(plan = plan, planAction = null, planProblem = null) }
        _executions.tryEmit(PlanExecution(clientTurnId, plan.id, plan.card.title))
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
