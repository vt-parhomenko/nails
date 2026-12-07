package ua.nails.core.network

import java.io.File
import java.nio.file.Files
import java.time.LocalDate
import java.time.OffsetDateTime
import java.util.UUID
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withTimeout
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Test
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentContext
import ua.nails.core.model.AgentEvent
import ua.nails.core.model.AgentInput
import ua.nails.core.model.AgentTurn
import ua.nails.core.model.AgentTurnStatus
import ua.nails.core.model.NewAgentTurn
import ua.nails.core.model.RecordedAudio
import ua.nails.core.model.Uuid7

/**
 * The assistant's commands against a real server (plan 1.6.1): a voice command as the app records it (M4A, AAC, 16 kHz
 * mono) with the context of a day, the same `client_turn_id` again, typed commands of the spec phrases, a context the
 * master does not see. Skipped unless `NAILS_LIVE_API` is set; without an OpenRouter key the server runs the stub, so
 * this checks the protocol, not the model (README «Перевірка проти сервера»):
 *
 *     NAILS_LIVE_API=http://localhost:8091/ ./gradlew :core:network:testDebugUnitTest --tests '*AgentLiveServerCheckTest' --rerun
 */
class AgentLiveServerCheckTest {
    private val baseUrl = System.getenv("NAILS_LIVE_API")
    private val phone = System.getenv("NAILS_LIVE_PHONE") ?: "+380501234567"
    private val code = System.getenv("NAILS_LIVE_CODE") ?: "000000"

    private val tokens = object : AuthTokenProvider {
        @Volatile var token: String? = null

        override fun currentToken(): String? = token

        override fun onUnauthorized(token: String) = Unit
    }

    private fun <T> ApiResult<T>.ok(what: String): T = when (this) {
        is ApiResult.Success -> value
        is ApiResult.Failure -> throw AssertionError("$what failed: ${error.problemCode} ${error.problem}", error)
    }

    private lateinit var agent: AgentNetworkDataSource
    private lateinit var master: MasterNetworkDataSource
    private lateinit var http: okhttp3.OkHttpClient

    private fun signIn() {
        val config = NetworkConfig(baseUrl!!, appVersionCode = 1)
        val client = createOkHttpClient(config, tokens, extraInterceptors = emptyList())
        http = client
        master = RetrofitMasterNetworkDataSource(createMasterApi(config, client), NetworkJson)
        agent = RetrofitAgentNetworkDataSource(createAgentApi(config, client), NetworkJson)
        tokens.token = runBlocking { master.issueToken(phone, code, "live-check-${UUID.randomUUID()}", "AgentLiveServerCheckTest").ok("sign-in").token }
    }

    /** The stub finishes a turn within a second or two; a real model — within 45 s. */
    private suspend fun finished(turn: AgentTurn): AgentTurn {
        repeat(60) {
            val now = agent.turn(turn.id).ok("turn")
            if (!now.status.isActive) return now
            delay(500)
        }
        throw AssertionError("turn ${turn.id} did not finish")
    }

    private fun recording(): File = File(Files.createTempDirectory("voice").toFile(), "command.m4a").apply {
        writeBytes(requireNotNull(AgentLiveServerCheckTest::class.java.classLoader?.getResource("voice/command.m4a")).readBytes())
    }

    @Test
    fun voiceAndTypedCommandsGoThroughTheAgent() = runBlocking {
        assumeTrue("NAILS_LIVE_API is not set", baseUrl != null)
        signIn()
        val day = AgentContext(screen = AgentContext.SCREEN_DAY, date = LocalDate.now().plusDays(2))

        // Voice: multipart with the recording and context[…] fields; the server keeps it and recognises it.
        val voice = NewAgentTurn(Uuid7.next().toString(), AgentCommand.Voice(RecordedAudio(recording(), 2_100), day), OffsetDateTime.now())
        val queued = agent.startTurn(voice).ok("voice command")
        assertEquals(AgentInput.VoiceServer, queued.input)
        assertEquals(voice.clientTurnId, queued.clientTurnId)
        assertEquals("a retry after a broken upload is the same turn", queued.id, agent.startTurn(voice).ok("voice again").id)
        val heard = finished(queued)
        assertEquals(AgentTurnStatus.Completed, heard.status)
        assertNotNull("recognised", heard.transcript)

        // Typed: a question gives an answer card, a booking gives a plan with its card.
        val question = agent.startTurn(NewAgentTurn(Uuid7.next().toString(), AgentCommand.Text("який доступний час є на манікюр післязавтра після обіду?"), OffsetDateTime.now())).ok("question")
        val answered = finished(question)
        assertEquals(AgentTurnStatus.Completed, answered.status)
        assertTrue("an answer card or a message", answered.answer != null || answered.message != null)
        answered.answer?.let { card -> assertTrue(card.blocks.all { it.fallbackText.isNotBlank() }) }

        val booking = agent.startTurn(NewAgentTurn(Uuid7.next().toString(), AgentCommand.Text("запиши Лену на пятнадцяту годину нігті"), OffsetDateTime.now())).ok("booking")
        val planned = finished(booking)
        val planId = planned.planId
        if (planId != null) {
            val plan = agent.plan(planId).ok("plan")
            assertTrue(plan.card.isPlan)
            assertTrue(plan.card.items.isNotEmpty())
        }

        // An appointment the master does not see: 422 on its context field, nothing started.
        val foreign = AgentContext(screen = AgentContext.SCREEN_APPOINTMENT, appointmentId = UUID.randomUUID().toString())
        val refused = agent.startTurn(NewAgentTurn(Uuid7.next().toString(), AgentCommand.Text("перенеси цей запис", foreign), OffsetDateTime.now()))
        val error = (refused as ApiResult.Failure).error
        assertEquals(setOf("context.appointment_id"), error.problem?.fieldErrors?.keys)

        // Cancelling: a running turn becomes cancelled, a finished one stays as it was.
        assertEquals(AgentTurnStatus.Completed, agent.cancelTurn(answered.id).ok("cancel a finished turn").status)
    }

    /**
     * Plan 1.6.2 against the server's Mercure hub: the turn's events reach the user's stream with its id, in order, and
     * the app reads every one of them; the result is the same as GET /agent/turns/{id}.
     */
    @Test
    fun theTurnsEventsComeThroughTheHub() = runBlocking {
        assumeTrue("NAILS_LIVE_API is not set", baseUrl != null)
        signIn()
        val events = Channel<AgentEvent>(Channel.UNLIMITED)
        val opened = CompletableDeferred<Unit>()
        val realtime = OkHttpRealtimeClient(realtimeHttpClient(http, extraInterceptors = emptyList()))
        val token = master.realtimeToken().ok("realtime token")
        val stream = launch(Dispatchers.IO) {
            realtime.events(token).collect { event ->
                when (event) {
                    RealtimeEvent.Opened -> opened.complete(Unit)
                    is RealtimeEvent.Message -> AgentEventParser.parse(event.type, event.data)?.let { events.send(it) }
                }
            }
        }
        withTimeout(10_000) { opened.await() }

        val turn = agent.startTurn(NewAgentTurn(Uuid7.next().toString(), AgentCommand.Text("який доступний час є на манікюр післязавтра після обіду?"), OffsetDateTime.now())).ok("question")
        val received = mutableListOf<AgentEvent.OfTurn>()
        withTimeout(30_000) {
            while (received.lastOrNull() !is AgentEvent.Completed && received.lastOrNull() !is AgentEvent.Failed) {
                (events.receive() as? AgentEvent.OfTurn)?.takeIf { it.turnId == turn.id }?.let(received::add)
            }
        }
        stream.cancel()

        assertTrue(received.first() is AgentEvent.Accepted)
        assertTrue("what the assistant is doing", received.any { it is AgentEvent.Status })
        assertTrue(received.last() is AgentEvent.Completed)
        val fromServer = agent.turn(turn.id).ok("turn")
        assertEquals(fromServer.message, received.filterIsInstance<AgentEvent.Message>().lastOrNull()?.text)
        assertEquals(fromServer.answer, received.filterIsInstance<AgentEvent.Answer>().lastOrNull()?.card)
    }
}
