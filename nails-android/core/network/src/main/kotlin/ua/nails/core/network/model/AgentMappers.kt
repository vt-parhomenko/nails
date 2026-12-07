package ua.nails.core.network.model

import java.time.OffsetDateTime
import java.time.format.DateTimeParseException
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.buildJsonObject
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
import ua.nails.core.model.CardSlot
import ua.nails.core.model.ChoiceOption
import ua.nails.core.model.PlanEdit
import ua.nails.core.model.PlanResult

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

/** The body of PATCH /agent/plans/{id}/items/{seq}: exactly one of `select`, `toggle`, `edit`, `exclude` as `{key, value}`. */
internal fun PlanEdit.toJson(): JsonObject = buildJsonObject {
    val (operation, value) = when (this@toJson) {
        is PlanEdit.Select -> "select" to JsonPrimitive(value)
        is PlanEdit.Toggle -> "toggle" to JsonPrimitive(value)
        is PlanEdit.Edit -> "edit" to JsonPrimitive(value)
        is PlanEdit.Exclude -> "exclude" to JsonPrimitive(value)
    }
    put(operation, buildJsonObject {
        put("key", JsonPrimitive(key))
        put("value", value)
    })
}

/** A plan without the resource around it: the `card` of 409 `plan_stale`, `plan_expired`, `undo_conflict`. */
internal fun AgentCard.toPlan(): AgentPlan? {
    val id = planId ?: return null
    return AgentPlan(id = id, status = status ?: AgentPlan.PROPOSED, version = version ?: 1, card = this)
}

/**
 * A card of card_schema 1 (architecture 8.5.4, 8.15). Lenient: a missing member gives an empty value, a block the app
 * does not know becomes [CardBlock.Other] with its `fallback_text`.
 */
internal fun JsonObject.toAgentCard(): AgentCard = AgentCard(
    kind = string("kind") ?: AgentCard.KIND_ANSWER,
    title = string("title")?.takeIf(String::isNotBlank),
    planId = string("plan_id"),
    version = (this["version"] as? JsonPrimitive)?.longOrNull,
    status = string("status"),
    origin = string("origin"),
    expiresAt = string("expires_at")?.let(::offsetDateTimeOrNull),
    notices = blocks("notices"),
    blocks = blocks("blocks"),
    items = (this["items"] as? JsonArray).orEmpty().mapNotNull { (it as? JsonObject)?.toCardItem() },
    actions = (this["actions"] as? JsonObject)?.let { actions ->
        CardActions(
            confirmEnabled = actions.boolean("confirm_enabled") ?: false,
            confirmLabel = actions.string("confirm_label"),
            rejectLabel = actions.string("reject_label"),
        )
    },
    result = (this["result"] as? JsonObject)?.let { result ->
        PlanResult(executed = result.int("executed") ?: 0, failed = result.int("failed") ?: 0, skipped = result.int("skipped") ?: 0)
    },
)

private fun JsonObject.toCardItem(): CardItem? {
    val seq = (this["seq"] as? JsonPrimitive)?.intOrNull ?: return null
    return CardItem(
        seq = seq,
        type = string("type").orEmpty(),
        status = string("status").orEmpty(),
        enabled = boolean("enabled") ?: true,
        blocks = blocks("blocks"),
        group = string("group"),
        execStatus = string("exec_status"),
    )
}

private fun JsonObject.blocks(key: String): List<CardBlock> =
    (this[key] as? JsonArray).orEmpty().mapNotNull { (it as? JsonObject)?.toCardBlock() }

/**
 * A block of card_schema 1 (architecture 8.5.4, server `Ai\Plan\Blocks`). A known type without the members it needs is
 * shown as an unknown one — by its `fallback_text`.
 */
private fun JsonObject.toCardBlock(): CardBlock {
    val type = string("type").orEmpty()
    val fallback = string("fallback_text").orEmpty()
    return when (type) {
        "header" -> string("text")?.let { CardBlock.Header(it, fallback) }
        "lines" -> (this["lines"] as? JsonArray)?.let { lines ->
            CardBlock.Lines(lines.mapNotNull { (it as? JsonPrimitive)?.contentOrNull }, fallback)
        }
        "diff_row" -> string("label")?.let { label -> CardBlock.DiffRow(label, string("before").orEmpty(), string("after").orEmpty(), fallback) }
        "toggle" -> {
            val key = string("key")
            val value = boolean("value")
            if (key != null && value != null) CardBlock.Toggle(key, string("label").orEmpty(), value, fallback) else null
        }
        "choice" -> string("key")?.let { key ->
            val options = (this["options"] as? JsonArray).orEmpty().mapNotNull { option ->
                (option as? JsonObject)?.let { o ->
                    val value = o.string("value") ?: return@let null
                    ChoiceOption(value = value, label = o.string("label") ?: value, hint = o.string("hint")?.takeIf(String::isNotBlank))
                }
            }
            options.takeIf { it.isNotEmpty() }?.let { CardBlock.Choice(key, string("label").orEmpty(), it, string("selected"), fallback) }
        }
        "slot_chips" -> {
            val slots = (this["slots"] as? JsonArray).orEmpty().mapNotNull { slot ->
                (slot as? JsonObject)?.let { s ->
                    val start = s.string("start") ?: return@let null
                    CardSlot(
                        start = start,
                        time = s.string("time") ?: start.substringAfter('T', "").take(TIME_LENGTH),
                        recommended = s.boolean("recommended") ?: false,
                        date = s.string("date"),
                        staffId = s.string("staff_id"),
                    )
                }
            }
            CardBlock.SlotChips(
                key = string("key"),
                label = string("label").orEmpty(),
                slots = slots,
                fallbackText = fallback,
                date = string("date"),
                serviceId = string("service_id"),
                addonIds = (this["addon_ids"] as? JsonArray).orEmpty().mapNotNull { (it as? JsonPrimitive)?.takeIf { p -> p.isString }?.contentOrNull },
            )
        }
        "text_editable" -> {
            val key = string("key")
            val value = string("value")
            if (key != null && value != null) {
                CardBlock.TextEditable(key, string("label").orEmpty(), value, string("sms_key"), string("sms_value"), fallback)
            } else {
                null
            }
        }
        "warning" -> string("text")?.let { CardBlock.Warning(it, fallback, string("source")) }
        "contact_action" -> string("client_id")?.let { clientId ->
            CardBlock.ContactAction(
                key = string("key"),
                clientId = clientId,
                label = string("label").orEmpty(),
                phone = string("phone")?.takeIf(String::isNotBlank),
                text = string("text").orEmpty(),
                smsBody = string("sms_body").orEmpty(),
                actions = (this["actions"] as? JsonArray).orEmpty().mapNotNull { (it as? JsonPrimitive)?.takeIf { p -> p.isString }?.contentOrNull },
                fallbackText = fallback,
            )
        }
        else -> null
    } ?: CardBlock.Other(type, fallback)
}

private fun offsetDateTimeOrNull(value: String): OffsetDateTime? = try {
    OffsetDateTime.parse(value)
} catch (_: DateTimeParseException) {
    null
}

private fun JsonObject.boolean(key: String): Boolean? = (this[key] as? JsonPrimitive)?.takeIf { !it.isString }?.booleanOrNull

private fun JsonObject.int(key: String): Int? = (this[key] as? JsonPrimitive)?.takeIf { !it.isString }?.intOrNull

private fun JsonObject.string(key: String): String? = (this[key] as? JsonPrimitive)?.takeIf { it.isString }?.contentOrNull

private fun JsonArray?.orEmpty(): List<JsonElement> = this ?: emptyList()

/** `HH:mm` of an ISO moment, when a chip has no `time`. */
private const val TIME_LENGTH = 5
