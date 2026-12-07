package ua.nails.core.model

import java.io.File
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.format.DateTimeParseException

/** How a command reached the server (architecture 8.5.1): `input` of POST /agent/turns. */
enum class AgentInput(val apiValue: String) {
    /** Audio recognised on the server (the microphone button, plan 1.6.1). */
    VoiceServer("voice_server"),

    /** Text of the built-in Android recognition (plan 1.6.5). */
    VoiceDevice("voice_device"),

    /** Typed text: the text field of the assistant, a clarification option, a correction. */
    Text("text"),
    ;

    companion object {
        fun fromApi(value: String?): AgentInput = entries.firstOrNull { it.apiValue == value } ?: Text
    }
}

/**
 * State of a turn on the server (architecture 8.14): queued → transcribing (audio only) → running → completed | failed;
 * cancelled — by the master or by a newer command.
 */
enum class AgentTurnStatus(val apiValue: String) {
    Queued("queued"),
    Transcribing("transcribing"),
    Running("running"),
    Completed("completed"),
    Failed("failed"),
    Cancelled("cancelled"),
    ;

    val isActive: Boolean get() = this == Queued || this == Transcribing || this == Running

    companion object {
        /** An unknown state of a newer server is treated as still running: the app asks again later. */
        fun fromApi(value: String?): AgentTurnStatus = entries.firstOrNull { it.apiValue == value } ?: Running
    }
}

/**
 * What the master has open when giving a command (`context` of POST /agent/turns, architecture 8.5.1, 10.3): the
 * assistant reads «цей запис», «на цей день» from it. Ids are only those the master sees (otherwise the server
 * answers 422). [screen] is a short name (`day`, `today`, `week`, `appointment`, `client`); with `day` the [date]
 * becomes the default date of a command without one.
 */
data class AgentContext(
    val screen: String? = null,
    val date: LocalDate? = null,
    val appointmentId: String? = null,
    val clientId: String? = null,
    val staffId: String? = null,
) {
    companion object {
        val None = AgentContext()

        /**
         * The day screen: `day` with the date makes it the default date of the command. Today is sent as `today`
         * without a date, so the server's own rule applies (today while the time has not passed, otherwise the next
         * working day) instead of forcing a time that is already over.
         */
        fun day(date: LocalDate, today: LocalDate, staffId: String? = null): AgentContext =
            if (date == today) AgentContext(screen = SCREEN_TODAY, staffId = staffId) else AgentContext(screen = SCREEN_DAY, date = date, staffId = staffId)

        const val SCREEN_DAY = "day"
        const val SCREEN_TODAY = "today"
        const val SCREEN_WEEK = "week"
        const val SCREEN_APPOINTMENT = "appointment"
        const val SCREEN_CLIENT = "client"
    }
}

/** A voice command recorded on the device: M4A (AAC, 16 kHz, mono) in the app's cache. */
data class RecordedAudio(val file: File, val durationMs: Long) {
    companion object {
        const val MIME_TYPE = "audio/mp4"

        /** The server's limits (architecture 8.3): 60 s and 2 MB. */
        const val MAX_DURATION_MS = 60_000L
        const val MAX_BYTES = 2L * 1024 * 1024
    }
}

/** A command for the assistant, as the master gave it. */
sealed interface AgentCommand {
    val context: AgentContext

    /** `input` of POST /agent/turns. */
    val input: AgentInput

    data class Voice(val audio: RecordedAudio, override val context: AgentContext = AgentContext.None) : AgentCommand {
        override val input: AgentInput get() = AgentInput.VoiceServer
    }

    /**
     * Typed text ([AgentInput.Text]) or text of the built-in recognition ([AgentInput.VoiceDevice]); [correctsTurnId]
     * — «Не те? Виправити» of an earlier turn (plan 1.6.4).
     */
    data class Text(
        val text: String,
        override val context: AgentContext = AgentContext.None,
        override val input: AgentInput = AgentInput.Text,
        val correctsTurnId: String? = null,
    ) : AgentCommand
}

/** A command as it goes to POST /agent/turns: [clientTurnId] (UUIDv7) is kept for every retry of the upload. */
data class NewAgentTurn(
    val clientTurnId: String,
    val command: AgentCommand,
    val clientNow: OffsetDateTime? = null,
)

/** A turn of the master agent (GET /agent/turns/{id}, architecture 8.14). */
data class AgentTurn(
    val id: String,
    val clientTurnId: String,
    val status: AgentTurnStatus,
    val input: AgentInput,
    /** Recognised or typed text; null while still recognising. */
    val transcript: String? = null,
    /** The short answer of the assistant (`turn.message`), one or two sentences. */
    val message: String? = null,
    /** The information card (`turn.answer`); null — none. */
    val answer: AgentCard? = null,
    /** The plan for confirmation (`turn.plan`); its card is GET /agent/plans/{id}. */
    val planId: String? = null,
    val clarification: AgentClarification? = null,
    val error: AgentTurnError? = null,
    val createdAt: OffsetDateTime? = null,
    val finishedAt: OffsetDateTime? = null,
)

/** A question of the assistant (`turn.clarification`): the answer is a new command, the options are ready texts. */
data class AgentClarification(val question: String, val options: List<String>)

/** Why a turn gave no result (`turn.failed`): a code of architecture 7.11 and the text for the master. */
data class AgentTurnError(val code: String, val message: String?) {
    companion object {
        const val STT_FAILED = "stt_failed"
        const val CREDITS_EXHAUSTED = "credits_exhausted"
        const val AI_DAILY_LIMIT = "ai_daily_limit"
    }
}

/**
 * A card of `card_schema: 1` (architecture 8.5.4): an answer card ([kind] `answer`, [blocks]) or a plan card ([kind]
 * `plan`, [items] and [actions]). Every block carries `fallback_text`: a block the app does not know is shown as that
 * text, so a new kind of block needs no new release (plan 1.6.3).
 */
data class AgentCard(
    val kind: String,
    val title: String? = null,
    val planId: String? = null,
    val version: Long? = null,
    val status: String? = null,
    /** `master_agent` — from a command, `undo` — puts another plan back. */
    val origin: String? = null,
    /** Until when the plan can be confirmed (15 minutes, architecture 8.15); the tenant's offset. */
    val expiresAt: OffsetDateTime? = null,
    /** Warnings over the items (texts of clients that look like commands for the assistant, plan 1.5.8). */
    val notices: List<CardBlock> = emptyList(),
    val blocks: List<CardBlock> = emptyList(),
    val items: List<CardItem> = emptyList(),
    val actions: CardActions? = null,
    /** How the execution went (a card of an executed or reverted plan). */
    val result: PlanResult? = null,
) {
    val isPlan: Boolean get() = kind == KIND_PLAN

    companion object {
        const val KIND_ANSWER = "answer"
        const val KIND_PLAN = "plan"
        const val ORIGIN_UNDO = "undo"
    }
}

/** One item of a plan card: what will change, with its own blocks. */
data class CardItem(
    val seq: Int,
    val type: String,
    val status: String,
    val enabled: Boolean,
    val blocks: List<CardBlock>,
    val group: String? = null,
    val execStatus: String? = null,
) {
    /** The master has to choose first (which client, another time). */
    val needsInput: Boolean get() = status == STATUS_NEEDS_INPUT

    /** Cannot be done as it is (the time is taken, a day off); alternatives are in the blocks. */
    val isConflict: Boolean get() = status == STATUS_CONFLICT

    companion object {
        const val STATUS_OK = "ok"
        const val STATUS_WARNING = "warning"
        const val STATUS_NEEDS_INPUT = "needs_input"
        const val STATUS_CONFLICT = "conflict"

        const val EXEC_PENDING = "pending"
        const val EXEC_EXECUTED = "executed"
        const val EXEC_FAILED = "failed"
        const val EXEC_SKIPPED = "skipped"
    }
}

data class CardActions(val confirmEnabled: Boolean, val confirmLabel: String?, val rejectLabel: String?)

/** Items of an executed plan by their outcome. */
data class PlanResult(val executed: Int, val failed: Int, val skipped: Int)

/**
 * A block of a card (architecture 8.5.4, 8.15). Blocks with a [key][Keyed.key] are what the master can change: the key
 * goes into PATCH /agent/plans/{id}/items/{seq} ([PlanEdit]). A block the app does not know (a newer server) is [Other]
 * and is shown as its [fallbackText].
 */
sealed interface CardBlock {
    val type: String
    val fallbackText: String

    /** A block the master can change in a plan: [key] says what PATCH changes. */
    sealed interface Keyed : CardBlock {
        val key: String
    }

    data class Header(val text: String, override val fallbackText: String) : CardBlock {
        override val type: String get() = "header"
    }

    data class Lines(val lines: List<String>, override val fallbackText: String) : CardBlock {
        override val type: String get() = "lines"
    }

    /** «[label]: [before] → [after]» — a day of the schedule, the time of an appointment. */
    data class DiffRow(val label: String, val before: String, val after: String, override val fallbackText: String) : CardBlock {
        override val type: String get() = "diff_row"
    }

    /** A switch: the item itself ([key] `enabled`) or a parameter of it (`notify_client`) — [PlanEdit.Toggle]. */
    data class Toggle(override val key: String, val label: String, val value: Boolean, override val fallbackText: String) : Keyed {
        override val type: String get() = "toggle"
    }

    /** One of several («Хто саме «Надя»?», [key] `client`) — [PlanEdit.Select] with the option's value. */
    data class Choice(
        override val key: String,
        val label: String,
        val options: List<ChoiceOption>,
        val selected: String?,
        override val fallbackText: String,
    ) : Keyed {
        override val type: String get() = "choice"
    }

    /**
     * Free times. In a plan card [key] (`start`) is set: a tap picks that time instead ([PlanEdit.Select] with the
     * slot's [CardSlot.start]). In an answer card [key] is null: a tap books the time by hand — for [serviceId] with
     * [addonIds] and the slot's master; [date] — the day of the chips, if they share one.
     */
    data class SlotChips(
        val key: String?,
        val label: String,
        val slots: List<CardSlot>,
        override val fallbackText: String,
        val date: String? = null,
        val serviceId: String? = null,
        val addonIds: List<String> = emptyList(),
    ) : CardBlock {
        override val type: String get() = "slot_chips"
    }

    /**
     * The text for the clients: the full one ([key] `text`, messengers, «Поділитися») and the short one for SMS
     * ([smsKey] `sms_text`) — [PlanEdit.Edit]. Placeholders like `{ім'я}` are filled for every client.
     */
    data class TextEditable(
        override val key: String,
        val label: String,
        val value: String,
        val smsKey: String?,
        val smsValue: String?,
        override val fallbackText: String,
    ) : Keyed {
        override val type: String get() = "text_editable"
    }

    /** [source] — `client_comment`/`client_name` for a warning about a client's text that looks like a command. */
    data class Warning(val text: String, override val fallbackText: String, val source: String? = null) : CardBlock {
        override val type: String get() = "warning"
    }

    /**
     * What the master does herself for a client (stage 1 has no channels, architecture 8.5.7 scenario 5): call
     * ([phone]), an SMS from her own phone with [smsBody], share or copy [text]. [actions] — which of [ACTION_CALL],
     * [ACTION_SMS], [ACTION_SHARE], [ACTION_COPY] there are (no phone — only share and copy). [key] (`recipient`) with
     * [clientId] takes the client off the list ([PlanEdit.Exclude]).
     */
    data class ContactAction(
        val key: String?,
        val clientId: String,
        val label: String,
        val phone: String?,
        val text: String,
        val smsBody: String,
        val actions: List<String>,
        override val fallbackText: String,
    ) : CardBlock {
        override val type: String get() = "contact_action"

        companion object {
            const val ACTION_CALL = "call"
            const val ACTION_SMS = "sms"
            const val ACTION_SHARE = "share"
            const val ACTION_COPY = "copy"
        }
    }

    data class Other(override val type: String, override val fallbackText: String) : CardBlock
}

/** An option of [CardBlock.Choice]: [hint] — the last visit and the phone's last digits. */
data class ChoiceOption(val value: String, val label: String, val hint: String? = null)

/**
 * A chip of [CardBlock.SlotChips]: [start] — the moment as the server wrote it (it goes back as is when chosen), [time]
 * `HH:mm`, [date] `YYYY-MM-DD` if given, [recommended] — clients see this time too (★), [staffId] — whose time it is.
 */
data class CardSlot(
    val start: String,
    val time: String,
    val recommended: Boolean,
    val date: String? = null,
    val staffId: String? = null,
) {
    /** The moment in the tenant's offset; null when it cannot be read. */
    val startsAt: OffsetDateTime?
        get() = try {
            OffsetDateTime.parse(start)
        } catch (_: DateTimeParseException) {
            null
        }
}

/**
 * One change of a plan item (PATCH /agent/plans/{id}/items/{seq}, architecture 8.15): exactly one operation with the
 * [key] of a block. The server dry-runs the whole plan again and answers with the next version of the card.
 */
sealed interface PlanEdit {
    val key: String

    /** A [CardBlock.Choice] option (`client`) or a [CardBlock.SlotChips] time (`start`). */
    data class Select(override val key: String, val value: String) : PlanEdit

    /** A [CardBlock.Toggle]. */
    data class Toggle(override val key: String, val value: Boolean) : PlanEdit

    /** A [CardBlock.TextEditable] text (`text`, `sms_text`). */
    data class Edit(override val key: String, val value: String) : PlanEdit

    /** Takes a client off the list ([CardBlock.ContactAction], key `recipient`, the client's id). */
    data class Exclude(override val key: String, val value: String) : PlanEdit
}

/** A plan of the assistant (GET /agent/plans/{id}, `turn.plan`, `plan.updated`, `plan.executed`). */
data class AgentPlan(val id: String, val status: String, val version: Long, val card: AgentCard) {
    /** Waits for the master: can be changed, confirmed or rejected. */
    val isOpen: Boolean get() = status == PROPOSED

    val isExecuted: Boolean get() = status == EXECUTED || status == PARTIALLY_EXECUTED

    /** Still open on the server but past [AgentCard.expiresAt]: confirming it would only get `plan_expired`. */
    fun isExpiredAt(now: Instant): Boolean = isOpen && card.expiresAt?.toInstant()?.isAfter(now) == false

    /**
     * Whether this description of the plan is not older than [known] (two answers and an event can cross): a newer
     * version wins; at the same version a later step does (proposed → executed → reverted), so a late `plan.updated`
     * never takes a confirmed plan back to «waits for confirmation».
     */
    fun isNotOlderThan(known: AgentPlan?): Boolean = when {
        known == null || known.id != id -> true
        version != known.version -> version > known.version
        else -> step(status) >= step(known.status)
    }

    companion object {
        const val PROPOSED = "proposed"
        const val EXECUTED = "executed"
        const val PARTIALLY_EXECUTED = "partially_executed"
        const val REJECTED = "rejected"
        const val EXPIRED = "expired"
        const val SUPERSEDED = "superseded"
        const val REVERTED = "reverted"

        private fun step(status: String): Int = when (status) {
            PROPOSED, "draft" -> 0
            REVERTED -> 2
            else -> 1
        }
    }
}

