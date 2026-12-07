package ua.nails.core.network

import java.time.format.DateTimeFormatter
import javax.inject.Inject
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.MultipartBody
import okhttp3.RequestBody.Companion.asRequestBody
import retrofit2.http.Body
import retrofit2.http.GET
import retrofit2.http.Header
import retrofit2.http.Multipart
import retrofit2.http.PATCH
import retrofit2.http.POST
import retrofit2.http.Part
import retrofit2.http.Path
import ua.nails.core.model.AgentCard
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentContext
import ua.nails.core.model.AgentPlan
import ua.nails.core.model.AgentTurn
import ua.nails.core.model.NewAgentTurn
import ua.nails.core.model.PlanEdit
import ua.nails.core.model.RecordedAudio
import ua.nails.core.network.model.AgentPlanDto
import ua.nails.core.network.model.AgentTurnDto
import ua.nails.core.network.model.toAgentCard
import ua.nails.core.network.model.toJson
import ua.nails.core.network.model.toModel
import ua.nails.core.network.model.toPlan

/** The master agent API (architecture 8.14, 8.15): commands and their turns, plans — edits, confirmation, undo. */
internal interface AgentApi {
    /** A voice command: multipart with the M4A file `audio` and the fields of [AgentNetworkDataSource.startTurn]. */
    @Multipart
    @POST("api/v1/agent/turns")
    suspend fun startVoiceTurn(@Part parts: List<MultipartBody.Part>): AgentTurnDto

    /** A typed command or text of the built-in recognition: JSON. */
    @POST("api/v1/agent/turns")
    suspend fun startTextTurn(@Body body: JsonObject): AgentTurnDto

    @GET("api/v1/agent/turns/{id}")
    suspend fun turn(@Path("id") id: String): AgentTurnDto

    @POST("api/v1/agent/turns/{id}/cancel")
    suspend fun cancelTurn(@Path("id") id: String): AgentTurnDto

    @GET("api/v1/agent/plans/{id}")
    suspend fun plan(@Path("id") id: String): AgentPlanDto

    /** One edit of an item; `If-Match` — the version of the card the master saw. */
    @PATCH("api/v1/agent/plans/{id}/items/{seq}")
    suspend fun editPlanItem(
        @Path("id") id: String,
        @Path("seq") seq: Int,
        @Header(HEADER_IF_MATCH) version: Long,
        @Body body: JsonObject,
    ): AgentPlanDto

    @POST("api/v1/agent/plans/{id}/confirm")
    suspend fun confirmPlan(@Path("id") id: String, @Header(HEADER_IDEMPOTENCY_KEY) key: String, @Body body: JsonObject): AgentPlanDto

    @POST("api/v1/agent/plans/{id}/reject")
    suspend fun rejectPlan(@Path("id") id: String): AgentPlanDto

    @POST("api/v1/agent/plans/{id}/undo")
    suspend fun undoPlan(@Path("id") id: String): AgentPlanDto
}

/** Typed access to the master agent; every call returns [ApiResult] instead of throwing. */
interface AgentNetworkDataSource {
    /**
     * POST /agent/turns → 202 with the turn `queued` (architecture 8.14). The same [NewAgentTurn.clientTurnId] again
     * returns the same turn: a retry after a broken upload never makes a second one. 402 `credits_exhausted`, 429
     * `ai_daily_limit` and `too_many_requests` (20 commands a minute), 422 `errors.audio` (empty, over 2 MB or 60 s,
     * format) or `errors.context.*` (an id the master no longer sees).
     */
    suspend fun startTurn(turn: NewAgentTurn): ApiResult<AgentTurn>

    /** The state and the result of an own turn: what the `turn.*` events would have brought. */
    suspend fun turn(id: String): ApiResult<AgentTurn>

    /** A running turn becomes `cancelled`; a finished one stays as it is. */
    suspend fun cancelTurn(id: String): ApiResult<AgentTurn>

    /** The plan and its card (`turn.plan` brings the same card). */
    suspend fun plan(id: String): ApiResult<AgentPlan>

    /**
     * PATCH /agent/plans/{id}/items/{seq} with `If-Match: <version>` (architecture 8.15): the server dry-runs the whole
     * plan again and answers with the next version of the card. 409 `plan_stale` (another version, the plan closed) and
     * `plan_expired` carry the fresh card ([agentPlanCard]); 422 — an edit the item does not take.
     */
    suspend fun editPlanItem(planId: String, seq: Int, version: Long, edit: PlanEdit): ApiResult<AgentPlan>

    /**
     * POST /agent/plans/{id}/confirm `{version, item_seqs}` → the card of the result (`executed` or
     * `partially_executed`, `exec_status` of every item). A new [idempotencyKey] for every tap of the master, the same
     * one for a retry after a broken connection (the server answers it with the stored result). 409 `plan_stale` — the
     * plan changed since the card was shown (the time was just taken): nothing was done, the fresh card ([agentPlanCard])
     * is saved as a new version to be confirmed again; 409 `plan_expired`; 422 `item_seqs` — an item still needs a choice.
     */
    suspend fun confirmPlan(planId: String, version: Long, itemSeqs: List<Int>?, idempotencyKey: String): ApiResult<AgentPlan>

    /** POST /agent/plans/{id}/reject: nothing changes, the plan becomes `rejected`. */
    suspend fun rejectPlan(planId: String): ApiResult<AgentPlan>

    /**
     * POST /agent/plans/{id}/undo (the snackbar «Відмінити», architecture 8.5.6): the reverse actions of the last
     * executed plan run at once; the answer is the executed undo plan. 409 `undo_conflict` — nothing undone: `detail`
     * for the master, `undo_reason`, the card that explains every item ([agentPlanCard]).
     */
    suspend fun undoPlan(planId: String): ApiResult<AgentPlan>
}

/** The fresh card of 409 `plan_stale`, `plan_expired` or `undo_conflict` (problem extension `card`). */
val ApiError.agentPlanCard: AgentCard?
    get() = (problem?.extensions?.get("card") as? JsonObject)?.toAgentCard()

/** The same card as a plan (it carries the id, status and version). */
val ApiError.agentPlan: AgentPlan?
    get() = agentPlanCard?.toPlan()

internal class RetrofitAgentNetworkDataSource @Inject constructor(
    private val api: AgentApi,
    private val json: Json,
) : AgentNetworkDataSource {

    override suspend fun startTurn(turn: NewAgentTurn): ApiResult<AgentTurn> = apiCall(json) {
        when (val command = turn.command) {
            is AgentCommand.Voice -> api.startVoiceTurn(voiceParts(turn, command))
            is AgentCommand.Text -> api.startTextTurn(textBody(turn, command))
        }.toModel()
    }

    override suspend fun turn(id: String): ApiResult<AgentTurn> = apiCall(json) { api.turn(id).toModel() }

    override suspend fun cancelTurn(id: String): ApiResult<AgentTurn> = apiCall(json) { api.cancelTurn(id).toModel() }

    override suspend fun plan(id: String): ApiResult<AgentPlan> = apiCall(json) { api.plan(id).toModel() }

    override suspend fun editPlanItem(planId: String, seq: Int, version: Long, edit: PlanEdit): ApiResult<AgentPlan> =
        apiCall(json) { api.editPlanItem(planId, seq, version, edit.toJson()).toModel() }

    override suspend fun confirmPlan(planId: String, version: Long, itemSeqs: List<Int>?, idempotencyKey: String): ApiResult<AgentPlan> =
        apiCall(json) {
            val body = buildJsonObject {
                put("version", version)
                itemSeqs?.let { seqs -> put("item_seqs", JsonArray(seqs.map { JsonPrimitive(it) })) }
            }
            api.confirmPlan(planId, idempotencyKey, body).toModel()
        }

    override suspend fun rejectPlan(planId: String): ApiResult<AgentPlan> = apiCall(json) { api.rejectPlan(planId).toModel() }

    override suspend fun undoPlan(planId: String): ApiResult<AgentPlan> = apiCall(json) { api.undoPlan(planId).toModel() }

    /** Context as `context[screen]`… form fields: the server takes them as an array (or a JSON string). */
    private fun voiceParts(turn: NewAgentTurn, command: AgentCommand.Voice): List<MultipartBody.Part> = buildList {
        add(MultipartBody.Part.createFormData("client_turn_id", turn.clientTurnId))
        add(MultipartBody.Part.createFormData("input", command.input.apiValue))
        add(MultipartBody.Part.createFormData("audio_duration_ms", command.audio.durationMs.coerceAtLeast(1).toString()))
        command.context.fields().forEach { (name, value) -> add(MultipartBody.Part.createFormData("context[$name]", value)) }
        turn.clientNow?.let { add(MultipartBody.Part.createFormData("client_now", it.format(DateTimeFormatter.ISO_OFFSET_DATE_TIME))) }
        add(
            MultipartBody.Part.createFormData(
                "audio",
                AUDIO_FILE_NAME,
                command.audio.file.asRequestBody(RecordedAudio.MIME_TYPE.toMediaType()),
            ),
        )
    }

    private fun textBody(turn: NewAgentTurn, command: AgentCommand.Text): JsonObject = buildJsonObject {
        put("client_turn_id", turn.clientTurnId)
        put("input", command.input.apiValue)
        put("text", command.text)
        val context = command.context.fields()
        if (context.isNotEmpty()) put("context", buildJsonObject { context.forEach { (name, value) -> put(name, value) } })
        turn.clientNow?.let { put("client_now", it.format(DateTimeFormatter.ISO_OFFSET_DATE_TIME)) }
        command.correctsTurnId?.let { put("corrects_turn_id", it) }
    }

    private fun AgentContext.fields(): List<Pair<String, String>> = listOfNotNull(
        screen?.let { "screen" to it },
        date?.let { "date" to it.toString() },
        appointmentId?.let { "appointment_id" to it },
        clientId?.let { "client_id" to it },
        staffId?.let { "staff_id" to it },
    )

    private companion object {
        const val AUDIO_FILE_NAME = "command.m4a"
    }
}
