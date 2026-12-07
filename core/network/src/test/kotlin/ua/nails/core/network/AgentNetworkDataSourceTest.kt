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
import ua.nails.core.model.PlanEdit
import ua.nails.core.model.PlanResult
import ua.nails.core.model.RecordedAudio
import ua.nails.core.network.model.toAgentCard

/**
 * The master agent API (plans 1.6.1–1.6.3) through the whole network layer: what POST /agent/turns sends (multipart
 * with the M4A and `context[…]` fields, or JSON), what the plan calls send (PATCH with `If-Match`, confirm with
 * `Idempotency-Key`), and how answers recorded from a local server stack are read (`server-v0/agent_*.json`, README there).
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
        assertEquals("master_agent", card.origin)
        assertEquals(OffsetDateTime.parse("2026-12-07T08:43:43+02:00"), card.expiresAt)
        assertTrue(card.items.isNotEmpty())
        val blocks = card.items.flatMap { it.blocks }
        assertTrue(blocks.first() is CardBlock.Header)
        assertTrue("no block of the server is unknown to the app", blocks.none { it is CardBlock.Other })
        assertTrue(blocks.all { it.fallbackText.isNotBlank() })
        assertEquals("Відхилити", card.actions?.rejectLabel)
    }

    /**
     * Every block of card_schema 1 the server makes (architecture 8.15, `Ai\Plan\Blocks`) is typed from the cards of the
     * five phrases recorded from a local server (plan 1.6.3); a block of a newer server stays its fallback text.
     */
    @Test
    fun everyBlockOfTheServerIsTyped() = runTest {
        listOf("agent_plan_choice_200.json", "agent_plan_schedule_200.json", "agent_plan_sick_day_200.json", "agent_plan_reject_200.json")
            .forEach { server.enqueue(answer(200, it)) }
        server.enqueue(answer(200, "agent_turn_answer_200.json"))

        val booking = (source.plan("p") as ApiResult.Success).value.card
        val schedule = (source.plan("p") as ApiResult.Success).value.card
        val sickDay = (source.plan("p") as ApiResult.Success).value.card
        val replaced = (source.plan("p") as ApiResult.Success).value.card
        val answer = requireNotNull((source.turn("t") as ApiResult.Success).value.answer)
        val blocks = listOf(booking, schedule, sickDay, replaced, answer).flatMap { card -> card.blocks + card.items.flatMap { it.blocks } }

        assertEquals(
            setOf("header", "lines", "diff_row", "toggle", "choice", "slot_chips", "text_editable", "warning", "contact_action"),
            blocks.map { it.type }.toSet(),
        )
        assertTrue(blocks.none { it is CardBlock.Other })

        // «запиши Лену…»: whom of the three, the chosen one first.
        val choice = booking.items.single().blocks.filterIsInstance<CardBlock.Choice>().single()
        assertEquals("client", choice.key)
        assertEquals("Інша «Лена»? (2)", choice.label)
        assertEquals(listOf("Олена Демо", "Олена Коваль", "Альона Ткач"), choice.options.map { it.label })
        assertEquals("30.11 · манікюр гігієнічний · ***01", choice.options.first().hint)
        assertEquals(choice.options.first().value, choice.selected)
        assertEquals("Записати", booking.actions?.confirmLabel)

        // The week: a day as «було → стане» and its switch.
        val monday = schedule.items.first().blocks
        assertEquals(CardBlock.DiffRow("Пн, 14 грудня", "09:00–18:00", "10:00–18:00", "Пн, 14 грудня: 09:00–18:00 → 10:00–18:00"), monday[0])
        assertEquals(CardBlock.Toggle("enabled", "Змінити цей день", true, "Змінити цей день: так"), monday[1])

        // The sick day: the text with its SMS version, a recipient with her own text and the manual actions.
        val broadcast = sickDay.items.single { it.type == "send_broadcast" }.blocks
        val text = broadcast.filterIsInstance<CardBlock.TextEditable>().single()
        assertEquals("text", text.key)
        assertEquals("sms_text", text.smsKey)
        assertTrue(text.value.contains("{ім'я}") && text.smsValue.orEmpty().contains("{посилання}"))
        val irina = broadcast.filterIsInstance<CardBlock.ContactAction>().first()
        assertEquals("recipient", irina.key)
        assertEquals("Ірина 09:30", irina.label)
        assertEquals("+380670000002", irina.phone)
        assertEquals(listOf("call", "sms", "share", "copy"), irina.actions)
        assertTrue(irina.smsBody.startsWith("Ірина, я захворіла: запис вт, 8 грудня о 09:30"))
        assertTrue(irina.text.contains("https://example.ua/demo/book"))

        // A taken time: the nearest free ones to pick instead (PATCH select start).
        val chips = replaced.items.flatMap { it.blocks }.filterIsInstance<CardBlock.SlotChips>().first()
        assertEquals("start", chips.key)
        assertEquals("2026-12-08T13:45:00+02:00", chips.slots.first().start)
        assertEquals("13:45", chips.slots.first().time)
        assertEquals("2026-12-08", chips.slots.first().date)

        // An answer's free times book by hand: the service, the master of every time.
        val free = answer.blocks.filterIsInstance<CardBlock.SlotChips>().first()
        assertNull(free.key)
        assertEquals("2026-12-09", free.date)
        assertEquals("01a24f2f-856d-7ce5-8a3f-ea9f0b2d5850", free.serviceId)
        assertTrue(free.slots.first().recommended)
        assertEquals("01a24f2f-8567-71be-a3b0-54b1ec6557fb", free.slots.first().staffId)
    }

    @Test
    fun aBlockOfANewerServerOrWithoutItsMembersIsItsText() {
        val card = Json.parseToJsonElement(
            """{"kind":"plan","items":[{"seq":1,"type":"x","status":"ok","enabled":true,"blocks":[
              {"type":"cost_estimate","percent":0.3,"fallback_text":"SMS спишуть ≈ 0,3% кредитів"},
              {"type":"toggle","label":"Без ключа","value":true,"fallback_text":"Без ключа: так"},
              {"type":"choice","key":"client","label":"Хто?","options":[],"fallback_text":"Хто?"}]}]}""",
        ).jsonObject.toAgentCard()

        assertEquals(
            listOf(
                CardBlock.Other("cost_estimate", "SMS спишуть ≈ 0,3% кредитів"),
                CardBlock.Other("toggle", "Без ключа: так"),
                CardBlock.Other("choice", "Хто?"),
            ),
            card.items.single().blocks,
        )
    }

    @Test
    fun anEditGoesWithTheVersionAndGivesTheNextCard() = runTest {
        server.enqueue(answer(200, "agent_plan_edit_200.json"))

        val plan = (source.editPlanItem("p1", 1, 1, PlanEdit.Select("client", "01a24f5a-be3e-78c0-b6f8-1a8b825cd7b2")) as ApiResult.Success).value

        val request = server.takeRequest()
        assertEquals("PATCH", request.method)
        assertEquals("/api/v1/agent/plans/p1/items/1", request.url.encodedPath)
        assertEquals("1", request.headers["If-Match"])
        assertEquals(
            """{"select":{"key":"client","value":"01a24f5a-be3e-78c0-b6f8-1a8b825cd7b2"}}""",
            request.body?.utf8(),
        )
        assertEquals(2L, plan.version)
        assertEquals(CardBlock.Header("Новий запис: Олена Коваль (***33)", "Новий запис: Олена Коваль (***33)"), plan.card.items.single().blocks.first())
        assertTrue("the warning of the other Olena is gone", plan.card.items.single().blocks.none { it is CardBlock.Warning })

        server.enqueue(answer(200, "agent_plan_toggle_200.json"))
        server.enqueue(answer(200, "agent_plan_edit_text_200.json"))
        server.enqueue(answer(200, "agent_plan_edit_text_200.json"))
        source.editPlanItem("p1", 2, 1, PlanEdit.Toggle("enabled", false))
        source.editPlanItem("p1", 5, 1, PlanEdit.Edit("text", "Добрий день, {ім'я}!"))
        source.editPlanItem("p1", 5, 2, PlanEdit.Exclude("recipient", "c3"))
        assertEquals("""{"toggle":{"key":"enabled","value":false}}""", server.takeRequest().body?.utf8())
        assertEquals("""{"edit":{"key":"text","value":"Добрий день, {ім'я}!"}}""", server.takeRequest().body?.utf8())
        assertEquals("""{"exclude":{"key":"recipient","value":"c3"}}""", server.takeRequest().body?.utf8())
    }

    @Test
    fun aConfirmationCarriesTheVersionTheItemsAndTheKeyAndGivesTheResult() = runTest {
        server.enqueue(answer(200, "agent_plan_sick_day_executed_200.json"))

        val plan = (source.confirmPlan("p1", 3, listOf(1, 2, 3, 4, 5), "k-1") as ApiResult.Success).value

        val request = server.takeRequest()
        assertEquals("POST", request.method)
        assertEquals("/api/v1/agent/plans/p1/confirm", request.url.encodedPath)
        assertEquals("k-1", request.headers["Idempotency-Key"])
        assertEquals("""{"version":3,"item_seqs":[1,2,3,4,5]}""", request.body?.utf8())
        assertTrue(plan.isExecuted)
        assertEquals(PlanResult(executed = 5, failed = 0, skipped = 0), plan.card.result)
        assertTrue(plan.card.items.all { it.execStatus == "executed" })
        assertEquals(false, plan.card.actions?.confirmEnabled)
        val recipients = plan.card.items.flatMap { it.blocks }.filterIsInstance<CardBlock.ContactAction>()
        assertEquals("the manual actions stay in the result card", listOf("Ірина 09:30", "Наталія 12:00"), recipients.map { it.label })
    }

    @Test
    fun rejectAndUndo() = runTest {
        server.enqueue(answer(200, "agent_plan_reject_200.json"))
        server.enqueue(answer(200, "agent_plan_undo_200.json"))

        val rejected = (source.rejectPlan("p1") as ApiResult.Success).value
        assertEquals("/api/v1/agent/plans/p1/reject", server.takeRequest().url.encodedPath)
        assertEquals("rejected", rejected.status)

        val undo = (source.undoPlan("p2") as ApiResult.Success).value
        val request = server.takeRequest()
        assertEquals("POST", request.method)
        assertEquals("/api/v1/agent/plans/p2/undo", request.url.encodedPath)
        assertEquals("executed", undo.status)
        assertEquals(AgentCard.ORIGIN_UNDO, undo.card.origin)
        assertEquals("Повернути як було", undo.card.title)
    }

    @Test
    fun refusalsOfAPlanCarryTheFreshCard() = runTest {
        server.enqueue(answer(409, "problem_409_plan_stale.json"))
        server.enqueue(answer(409, "problem_409_undo_conflict.json"))
        server.enqueue(answer(422, "problem_422_plan_confirm.json"))

        val stale = (source.editPlanItem("01a24f5a-bf0a-72f8-ba49-24174ea58d32", 1, 1, PlanEdit.Select("client", "c1")) as ApiResult.Failure).error
        assertEquals(ProblemCode.PLAN_STALE, stale.problemCode)
        assertEquals("Від показу картки щось змінилося — перегляньте оновлену картку.", stale.problem?.detail)
        val fresh = requireNotNull(stale.agentPlan)
        assertEquals("01a24f5a-bf0a-72f8-ba49-24174ea58d32", fresh.id)
        assertEquals(2L, fresh.version)
        assertTrue(fresh.isOpen)

        val undo = (source.undoPlan("p1") as ApiResult.Failure).error
        assertEquals(ProblemCode.UNDO_CONFLICT, undo.problemCode)
        assertEquals("Цю дію вже відкочено.", undo.problem?.detail)
        assertEquals("already_reverted", undo.problem?.stringExtension("undo_reason"))
        assertNull(undo.agentPlanCard)

        val unresolved = (source.confirmPlan("p1", 1, listOf(1, 2, 3, 4), "k") as ApiResult.Failure).error
        assertEquals(listOf("Спершу оберіть клієнтку чи інший час у пунктах з позначкою."), unresolved.problem?.fieldErrors?.get("item_seqs"))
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
