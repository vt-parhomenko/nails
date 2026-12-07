package ua.nails.core.network.model

import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

// Wire format of the master agent (architecture 8.14, 8.15; contract notes in docs/api-contract-v0.md). Cards stay
// JSON objects here: blocks of card_schema 1 vary by type, and a block the app does not know keeps its fallback_text.

/** `AgentTurnResource`: POST /agent/turns (202), GET /agent/turns/{id}, POST …/cancel. */
@Serializable
internal data class AgentTurnDto(
    val id: String,
    @SerialName("client_turn_id") val clientTurnId: String,
    val status: String,
    val input: String,
    val transcript: String? = null,
    val message: String? = null,
    val answer: JsonObject? = null,
    @SerialName("plan_id") val planId: String? = null,
    val clarification: AgentClarificationDto? = null,
    val error: AgentTurnErrorDto? = null,
    @SerialName("created_at") val createdAt: String? = null,
    @SerialName("finished_at") val finishedAt: String? = null,
)

@Serializable
internal data class AgentClarificationDto(
    val question: String = "",
    val options: List<String> = emptyList(),
)

@Serializable
internal data class AgentTurnErrorDto(
    val code: String,
    val message: String? = null,
)

/** `AgentPlanResource`: GET /agent/plans/{id}. */
@Serializable
internal data class AgentPlanDto(
    val id: String,
    val status: String,
    val version: Long,
    val card: JsonObject,
)
