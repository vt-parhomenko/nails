package ua.nails.core.model

import java.io.File
import java.time.LocalDate
import java.time.OffsetDateTime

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
 * text, so a new kind of block needs no new release. The full renderer with edits and confirmation is plan 1.6.3.
 */
data class AgentCard(
    val kind: String,
    val title: String? = null,
    val planId: String? = null,
    val version: Long? = null,
    val status: String? = null,
    /** Warnings over the items (texts of clients that look like commands for the assistant, plan 1.5.8). */
    val notices: List<CardBlock> = emptyList(),
    val blocks: List<CardBlock> = emptyList(),
    val items: List<CardItem> = emptyList(),
    val actions: CardActions? = null,
) {
    val isPlan: Boolean get() = kind == KIND_PLAN

    companion object {
        const val KIND_ANSWER = "answer"
        const val KIND_PLAN = "plan"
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
)

data class CardActions(val confirmEnabled: Boolean, val confirmLabel: String?, val rejectLabel: String?)

/** A block of a card; anything but the plain text blocks is [Other] until the renderer of plan 1.6.3. */
sealed interface CardBlock {
    val type: String
    val fallbackText: String

    data class Header(val text: String, override val fallbackText: String) : CardBlock {
        override val type: String get() = "header"
    }

    data class Lines(val lines: List<String>, override val fallbackText: String) : CardBlock {
        override val type: String get() = "lines"
    }

    data class Warning(val text: String, override val fallbackText: String) : CardBlock {
        override val type: String get() = "warning"
    }

    data class Other(override val type: String, override val fallbackText: String) : CardBlock
}

/** A plan of the assistant (GET /agent/plans/{id}, `turn.plan`, `plan.updated`, `plan.executed`). */
data class AgentPlan(val id: String, val status: String, val version: Long, val card: AgentCard)

