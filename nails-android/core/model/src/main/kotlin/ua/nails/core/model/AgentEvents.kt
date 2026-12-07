package ua.nails.core.model

/**
 * Events of the assistant in the user's realtime topic (architecture 7.7, 8.14, 8.15; plan 1.6.2). Every turn event
 * names its turn: events of a turn the app does not follow are dropped. The stream is not the source of truth — after a
 * break the app reads GET /agent/turns/{id} and GET /agent/plans/{id}.
 */
sealed interface AgentEvent {
    sealed interface OfTurn : AgentEvent {
        val turnId: String
    }

    /** The server took the turn into work (`transcribing` for voice, `running` for text). */
    data class Accepted(override val turnId: String, val status: AgentTurnStatus) : OfTurn

    /** The recognised text of a voice command. */
    data class Transcript(override val turnId: String, val text: String) : OfTurn

    /** What the assistant is doing now («Шукаю клієнток «Надя»…»). */
    data class Status(override val turnId: String, val text: String) : OfTurn

    /** The short answer, one or two sentences. */
    data class Message(override val turnId: String, val text: String) : OfTurn

    /** An information card. */
    data class Answer(override val turnId: String, val card: AgentCard) : OfTurn

    /** A plan to confirm (instead of [Answer]). */
    data class Plan(override val turnId: String, val plan: AgentPlan) : OfTurn

    /** A question of the assistant; the answer is a new command. */
    data class Clarification(override val turnId: String, val clarification: AgentClarification) : OfTurn

    data class Completed(override val turnId: String) : OfTurn

    data class Failed(override val turnId: String, val error: AgentTurnError) : OfTurn

    /** `plan.updated` (an edit, a rejection) or `plan.executed` (confirmed or undone) on any device. */
    data class PlanChanged(val planId: String, val card: AgentCard, val executed: Boolean) : AgentEvent
}
