package ua.nails.core.network

import java.io.File
import java.nio.file.Files
import java.time.LocalDate
import java.time.OffsetDateTime
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.Headers
import okhttp3.Headers.Companion.headersOf
import okhttp3.MultipartReader
import okio.Buffer
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import ua.nails.core.model.AgentCard
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentContext
import ua.nails.core.model.AgentInput
import ua.nails.core.model.AgentTurnStatus
import ua.nails.core.model.CardBlock
import ua.nails.core.model.NewAgentTurn
import ua.nails.core.model.RecordedAudio

/**
 * The master agent API (plans 1.6.1, 1.6.2) through the whole network layer: what POST /agent/turns sends (multipart
 * with the M4A and `context[…]` fields, or JSON) and how answers recorded from a local server stack are read
 * (`server-v0/agent_*.json`, README there).
 */
class AgentNetworkDataSourceTest {
    private lateinit var server: MockWebServer
    private lateinit var source: AgentNetworkDataSource
    private val tokens = object : AuthTokenProvider {
        override fun currentToken(): String = "1|abc"
        override fun onUnauthorized(token: String) = Unit
    }

    @Before
    fun setUp() {
        server = MockWebServer()
        server.start()
        val config = NetworkConfig(baseUrl = server.url("/").toString(), appVersionCode = 42)
        val client = createOkHttpClient(config, tokens, extraInterceptors = emptyList())
        source = RetrofitAgentNetworkDataSource(createAgentApi(config, client), NetworkJson)
    }

    @After
    fun tearDown() = server.close()

    private fun fixture(name: String): String =
        requireNotNull(javaClass.classLoader?.getResource("server-v0/$name")) { "no fixture $name" }.readText()

    private fun answer(code: Int, name: String) = MockResponse(
        code = code,
        headers = headersOf("Content-Type", if (name.startsWith("problem_")) "application/problem+json" else "application/json"),
        body = fixture(name),
    )

    private val clientTurnId = "01938f4e-8a52-7c3a-9d61-4b2f7e1a0c55"
    private val now = OffsetDateTime.parse("2026-12-07T12:00:00+02:00")

    @Test
    fun aVoiceCommandIsMultipartWithTheAudioAndTheContextFields() = runTest {
        server.enqueue(answer(202, "agent_turn_voice_202.json"))
        val audio = File(Files.createTempDirectory("voice").toFile(), "x.m4a").apply { writeBytes(byteArrayOf(0, 0, 0, 24, 102, 116, 121, 112)) }
        val context = AgentContext(screen = AgentContext.SCREEN_DAY, date = LocalDate.of(2026, 12, 9), staffId = "s1")

        val turn = (source.startTurn(NewAgentTurn(clientTurnId, AgentCommand.Voice(RecordedAudio(audio, 2_100), context), now)) as ApiResult.Success).value

        val request = server.takeRequest()
        assertEquals("POST", request.method)
        assertEquals("/api/v1/agent/turns", request.url.encodedPath)
        assertEquals("Bearer 1|abc", request.headers["Authorization"])
        assertTrue(request.headers["Content-Type"].orEmpty().startsWith("multipart/form-data"))
        val boundary = request.headers["Content-Type"].orEmpty().substringAfter("boundary=")
        val parts = mutableMapOf<String, Pair<Headers, String>>()
        MultipartReader(Buffer().write(requireNotNull(request.body)), boundary).use { reader ->
            while (true) {
                val part = reader.nextPart() ?: break
                val name = part.headers["Content-Disposition"].orEmpty().substringAfter("name=\"").substringBefore("\"")
                parts[name] = part.headers to part.body.readUtf8()
            }
        }
        assertEquals(
            mapOf(
                "client_turn_id" to clientTurnId,
                "input" to "voice_server",
                "audio_duration_ms" to "2100",
                "context[screen]" to "day",
                "context[date]" to "2026-12-09",
                "context[staff_id]" to "s1",
                "client_now" to "2026-12-07T12:00:00+02:00",
            ),
            parts.filterKeys { it != "audio" }.mapValues { it.value.second },
        )
        val (audioHeaders, _) = parts.getValue("audio")
        assertEquals("form-data; name=\"audio\"; filename=\"command.m4a\"", audioHeaders["Content-Disposition"])
        assertEquals("audio/mp4", audioHeaders["Content-Type"])

        assertEquals("01a24f30-b4da-7d37-b327-6dc34a3a8e13", turn.id)
        assertEquals(AgentTurnStatus.Queued, turn.status)
        assertEquals(AgentInput.VoiceServer, turn.input)
        assertNull("recognised later", turn.transcript)
    }

    @Test
    fun aTypedCommandIsJson() = runTest {
        server.enqueue(answer(202, "agent_turn_202.json"))
        val command = AgentCommand.Text("що в мене завтра?", AgentContext(screen = AgentContext.SCREEN_TODAY))

        val turn = (source.startTurn(NewAgentTurn(clientTurnId, command, now)) as ApiResult.Success).value

        val request = server.takeRequest()
        val body = Json.parseToJsonElement(request.body?.utf8().orEmpty()).jsonObject
        assertEquals(clientTurnId, body["client_turn_id"]?.jsonPrimitive?.content)
        assertEquals("text", body["input"]?.jsonPrimitive?.content)
        assertEquals("що в мене завтра?", body["text"]?.jsonPrimitive?.content)
        assertEquals(mapOf("screen" to "today"), (body["context"] as JsonObject).mapValues { it.value.jsonPrimitive.content })
        assertEquals("2026-12-07T12:00:00+02:00", body["client_now"]?.jsonPrimitive?.content)
        assertNull(body["corrects_turn_id"])
        assertEquals(AgentTurnStatus.Queued, turn.status)
        assertEquals("запиши Лену на пятнадцяту годину нігті", turn.transcript)
    }

    @Test
    fun turnsWithAnAnswerAPlanAnErrorOrCancelledAreRead() = runTest {
        server.enqueue(answer(200, "agent_turn_answer_200.json"))
        server.enqueue(answer(200, "agent_turn_plan_200.json"))
        server.enqueue(answer(200, "agent_turn_failed_200.json"))
        server.enqueue(answer(200, "agent_turn_cancelled_200.json"))

        val answered = (source.turn("t1") as ApiResult.Success).value
        assertEquals("/api/v1/agent/turns/t1", server.takeRequest().url.encodedPath)
        assertEquals(AgentTurnStatus.Completed, answered.status)
        assertEquals("Ось вільний час на манікюр післязавтра після обіду.", answered.message)
        val card = requireNotNull(answered.answer)
        assertEquals(AgentCard.KIND_ANSWER, card.kind)
        assertEquals("Ср, 9 грудня, після 13:00", card.title)
        assertEquals(listOf("slot_chips", "slot_chips"), card.blocks.map { it.type })
        assertEquals("Манікюр із покриттям гель-лаком (1,5 год): 13:45★, 15:15★", card.blocks.first().fallbackText)

        val planned = (source.turn("t2") as ApiResult.Success).value
        server.takeRequest()
        assertEquals(AgentInput.VoiceServer, planned.input)
        assertEquals("відміни всі мої записи на завтра, я захворіла", planned.transcript)
        assertEquals("01a24f30-b8f6-708b-b353-4c6a7fbd9840", planned.planId)
        assertNull(planned.answer)

        val failed = (source.turn("t3") as ApiResult.Success).value
        server.takeRequest()
        assertEquals(AgentTurnStatus.Failed, failed.status)
        assertEquals("turn_budget_exceeded", failed.error?.code)
        assertEquals("Команда вийшла задовгою — спробуйте розбити на частини.", failed.error?.message)

        val cancelled = (source.cancelTurn("t4") as ApiResult.Success).value
        val cancel = server.takeRequest()
        assertEquals("POST", cancel.method)
        assertEquals("/api/v1/agent/turns/t4/cancel", cancel.url.encodedPath)
        assertEquals(AgentTurnStatus.Cancelled, cancelled.status)
    }

    @Test
    fun aPlanCardKeepsEveryBlockWithItsFallbackText() = runTest {
        server.enqueue(answer(200, "agent_plan_200.json"))

        val plan = (source.plan("p1") as ApiResult.Success).value

        assertEquals("/api/v1/agent/plans/p1", server.takeRequest().url.encodedPath)
        assertEquals("superseded", plan.status)
        val card = plan.card
        assertTrue(card.isPlan)
        assertEquals(plan.id, card.planId)
        assertTrue(card.items.isNotEmpty())
        val blocks = card.items.flatMap { it.blocks }
        assertTrue(blocks.first() is CardBlock.Header)
        assertTrue("known text blocks are typed", blocks.any { it is CardBlock.Lines } && blocks.any { it is CardBlock.Warning })
        val contact = blocks.first { it.type == "contact_action" }
        assertTrue("an unknown block keeps its text (architecture 8.5.4)", contact is CardBlock.Other && contact.fallbackText.isNotBlank())
        assertTrue(blocks.all { it.fallbackText.isNotBlank() })
        assertEquals("Відхилити", card.actions?.rejectLabel)
    }

    @Test
    fun refusalsOfACommandKeepTheirCodes() = runTest {
        server.enqueue(answer(402, "problem_402_credits_exhausted.json"))
        server.enqueue(answer(429, "problem_429_ai_daily_limit.json"))
        server.enqueue(answer(422, "problem_422_agent_audio.json"))
        server.enqueue(answer(422, "problem_422_agent_context.json"))
        val command = NewAgentTurn(clientTurnId, AgentCommand.Text("що в мене завтра?"), now)

        val credits = (source.startTurn(command) as ApiResult.Failure).error
        assertEquals(ProblemCode.CREDITS_EXHAUSTED, credits.problemCode)
        assertEquals("Кредити AI вичерпано. Дії можна виконати вручну.", credits.problem?.detail)

        val daily = (source.startTurn(command) as ApiResult.Failure).error
        assertTrue(daily is ApiError.RateLimited)
        assertEquals(ProblemCode.AI_DAILY_LIMIT, daily.problemCode)

        val audio = (source.startTurn(command) as ApiResult.Failure).error
        assertEquals(listOf("Аудіо порожнє. Запишіть команду ще раз."), audio.problem?.fieldErrors?.get("audio"))

        val context = (source.startTurn(command) as ApiResult.Failure).error
        assertEquals(setOf("context.appointment_id"), context.problem?.fieldErrors?.keys)
    }
}
