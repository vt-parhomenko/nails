package ua.nails.core.network.model

import java.time.OffsetDateTime
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.intOrNull
import kotlinx.serialization.json.longOrNull
import ua.nails.core.model.AgentCard
import ua.nails.core.model.AgentClarification
import ua.nails.core.model.AgentInput
import ua.nails.core.model.AgentPlan
import ua.nails.core.model.AgentTurn
import ua.nails.core.model.AgentTurnError
import ua.nails.core.model.AgentTurnStatus
import ua.nails.core.model.CardActions
import ua.nails.core.model.CardBlock
import ua.nails.core.model.CardItem

internal fun AgentTurnDto.toModel(): AgentTurn = AgentTurn(
    id = id,
    clientTurnId = clientTurnId,
    status = AgentTurnStatus.fromApi(status),
    input = AgentInput.fromApi(input),
    transcript = transcript,
    message = message?.takeIf(String::isNotBlank),
    answer = answer?.toAgentCard(),
    planId = planId,
    clarification = clarification?.toModel(),
    error = error?.let { AgentTurnError(it.code, it.message) },
    createdAt = createdAt?.let(OffsetDateTime::parse),
    finishedAt = finishedAt?.let(OffsetDateTime::parse),
)

internal fun AgentClarificationDto.toModel(): AgentClarification? =
    question.takeIf(String::isNotBlank)?.let { AgentClarification(it, options.filter(String::isNotBlank)) }

internal fun AgentPlanDto.toModel(): AgentPlan = AgentPlan(id = id, status = status, version = version, card = card.toAgentCard())

/**
 * A card of card_schema 1 (architecture 8.5.4). Lenient: a missing member gives an empty value, a block the app does
 * not know becomes [CardBlock.Other] with its `fallback_text`.
 */
internal fun JsonObject.toAgentCard(): AgentCard = AgentCard(
    kind = string("kind") ?: AgentCard.KIND_ANSWER,
    title = string("title")?.takeIf(String::isNotBlank),
    planId = string("plan_id"),
    version = (this["version"] as? JsonPrimitive)?.longOrNull,
    status = string("status"),
    notices = blocks("notices"),
    blocks = blocks("blocks"),
    items = (this["items"] as? JsonArray).orEmpty().mapNotNull { (it as? JsonObject)?.toCardItem() },
    actions = (this["actions"] as? JsonObject)?.let { actions ->
        CardActions(
            confirmEnabled = (actions["confirm_enabled"] as? JsonPrimitive)?.booleanOrNull ?: false,
            confirmLabel = actions.string("confirm_label"),
            rejectLabel = actions.string("reject_label"),
        )
    },
)

private fun JsonObject.toCardItem(): CardItem? {
    val seq = (this["seq"] as? JsonPrimitive)?.intOrNull ?: return null
    return CardItem(
        seq = seq,
        type = string("type").orEmpty(),
        status = string("status").orEmpty(),
        enabled = (this["enabled"] as? JsonPrimitive)?.booleanOrNull ?: true,
        blocks = blocks("blocks"),
        group = string("group"),
        execStatus = string("exec_status"),
    )
}

private fun JsonObject.blocks(key: String): List<CardBlock> =
    (this[key] as? JsonArray).orEmpty().mapNotNull { (it as? JsonObject)?.toCardBlock() }

private fun JsonObject.toCardBlock(): CardBlock {
    val type = string("type").orEmpty()
    val fallback = string("fallback_text").orEmpty()
    return when (type) {
        "header" -> string("text")?.let { CardBlock.Header(it, fallback) }
        "lines" -> (this["lines"] as? JsonArray)?.let { lines ->
            CardBlock.Lines(lines.mapNotNull { (it as? JsonPrimitive)?.contentOrNull }, fallback)
        }
        "warning" -> string("text")?.let { CardBlock.Warning(it, fallback) }
        else -> null
    } ?: CardBlock.Other(type, fallback)
}

private fun JsonObject.string(key: String): String? = (this[key] as? JsonPrimitive)?.takeIf { it.isString }?.contentOrNull

private fun JsonArray?.orEmpty(): List<JsonElement> = this ?: emptyList()
