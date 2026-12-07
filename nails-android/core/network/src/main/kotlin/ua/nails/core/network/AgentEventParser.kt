package ua.nails.core.network

import kotlinx.serialization.SerializationException
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.longOrNull
import ua.nails.core.model.AgentClarification
import ua.nails.core.model.AgentEvent
import ua.nails.core.model.AgentPlan
import ua.nails.core.model.AgentTurnError
import ua.nails.core.model.AgentTurnStatus
import ua.nails.core.network.model.toAgentCard

/**
 * Agent events of the Mercure stream (`event:` type and JSON `data:`, architecture 7.7, 8.14, 8.15) as [AgentEvent].
 * Anything else — calendar events, an unknown agent event of a newer server, a broken payload — gives null.
 */
object AgentEventParser {
    fun parse(type: String, data: String?): AgentEvent? {
        if (!type.startsWith(TURN) && !type.startsWith(PLAN)) return null
        val json = data?.let {
            try {
                NetworkJson.parseToJsonElement(it) as? JsonObject
            } catch (_: SerializationException) {
                null
            }
        } ?: return null
        if (type.startsWith(PLAN)) {
            val planId = json.string("plan_id") ?: return null
            val card = (json["card"] as? JsonObject)?.toAgentCard() ?: return null
            return when (type) {
                "plan.updated" -> AgentEvent.PlanChanged(planId, card, executed = false)
                "plan.executed" -> AgentEvent.PlanChanged(planId, card, executed = true)
                else -> null
            }
        }
        val turnId = json.string("turn_id") ?: return null
        return when (type) {
            "turn.accepted" -> AgentEvent.Accepted(turnId, AgentTurnStatus.fromApi(json.string("status")))
            "turn.transcript" -> json.string("text")?.let { AgentEvent.Transcript(turnId, it) }
            "turn.status" -> json.string("text")?.let { AgentEvent.Status(turnId, it) }
            "turn.message" -> json.string("text")?.takeIf(String::isNotBlank)?.let { AgentEvent.Message(turnId, it) }
            "turn.answer" -> (json["card"] as? JsonObject)?.let { AgentEvent.Answer(turnId, it.toAgentCard()) }
            "turn.plan" -> {
                val planId = json.string("plan_id") ?: return null
                val card = (json["card"] as? JsonObject)?.toAgentCard() ?: return null
                val version = (json["version"] as? JsonPrimitive)?.longOrNull ?: card.version ?: 1
                AgentEvent.Plan(turnId, AgentPlan(planId, card.status ?: PROPOSED, version, card))
            }
            "turn.clarification" -> json.string("question")?.takeIf(String::isNotBlank)?.let { question ->
                val options = (json["options"] as? JsonArray).orEmpty().mapNotNull { (it as? JsonPrimitive)?.contentOrNull?.takeIf(String::isNotBlank) }
                AgentEvent.Clarification(turnId, AgentClarification(question, options))
            }
            "turn.completed" -> AgentEvent.Completed(turnId)
            "turn.failed" -> AgentEvent.Failed(turnId, AgentTurnError(json.string("code") ?: "internal_error", json.string("message")))
            else -> null
        }
    }

    private fun JsonObject.string(key: String): String? = (this[key] as? JsonPrimitive)?.takeIf { it.isString }?.contentOrNull

    private fun JsonArray?.orEmpty() = this ?: JsonArray(emptyList())

    private const val TURN = "turn."
    private const val PLAN = "plan."
    private const val PROPOSED = "proposed"
}
