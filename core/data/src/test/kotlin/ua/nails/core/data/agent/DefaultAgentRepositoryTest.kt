package ua.nails.core.data.agent

import java.io.File
import java.io.IOException
import java.nio.file.Files
import java.time.Clock
import java.time.Instant
import java.time.ZoneId
import java.time.ZoneOffset
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.data.SessionRepository
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentContext
import ua.nails.core.model.AgentPlan
import ua.nails.core.model.AgentTurn
import ua.nails.core.model.AgentTurnStatus
import ua.nails.core.model.NewAgentTurn
import ua.nails.core.model.RecordedAudio
import ua.nails.core.model.Session
import ua.nails.core.network.AgentNetworkDataSource
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.Problem

/** Commands on their way to POST /agent/turns (plan 1.6.1): retries with the same id, «Повторити», 10 minutes. */
@OptIn(ExperimentalCoroutinesApi::class)
class DefaultAgentRepositoryTest {
    private var now = Instant.parse("2026-12-07T08:00:00Z")
    private val clock = object : Clock() {
        override fun instant(): Instant = now
        override fun getZone(): ZoneId = ZoneOffset.UTC
        override fun withZone(zone: ZoneId?): Clock = this
    }
    private val network = AgentNetwork()
    private val recordings = TempRecordings()
    private val sessions = Sessions()

    private fun TestScope.repository(): DefaultAgentRepository =
        DefaultAgentRepository(network, recordings, sessions, clock, backgroundScope).also { runCurrent() }

    /** Every retry pause is over (the repository runs in `backgroundScope`, which `advanceUntilIdle` skips). */
    private fun TestScope.settle() = advanceTimeBy(60_000)

    private fun voice(): AgentCommand.Voice =
        AgentCommand.Voice(RecordedAudio(recordings.record(), 4_200), AgentContext(screen = AgentContext.SCREEN_TODAY))

    @Test
    fun aCommandGoesWithAUuid7AndTheServersTurnComesBack() = runTest {
        val repository = repository()
        val command = voice()

        val id = repository.send(command)
        runCurrent()

        assertEquals("7", id.substring(14, 15))
        val sent = network.started.single()
        assertEquals(id, sent.clientTurnId)
        assertEquals(command, sent.command)
        assertEquals("2026-12-07T08:00Z", sent.clientNow.toString())
        val exchange = repository.conversation.value.exchanges.single()
        assertEquals(AgentUpload.Accepted, exchange.upload)
        assertEquals(AgentTurnStatus.Queued, exchange.turn?.status)
        assertFalse("the server keeps the audio now", command.audio.file.exists())
    }

    @Test
    fun aBrokenConnectionIsRetriedThreeTimesWithTheSameId() = runTest {
        val repository = repository()
        network.failures += List(3) { ApiError.Network(IOException("broken")) }
        val id = repository.send(AgentCommand.Text("що в мене завтра?"))

        runCurrent()
        assertEquals(AgentUpload.Sending(attempt = 1), repository.conversation.value.last?.upload)
        advanceTimeBy(1_001)
        assertEquals(AgentUpload.Sending(attempt = 2), repository.conversation.value.last?.upload)
        advanceTimeBy(2_001)
        assertEquals(AgentUpload.Sending(attempt = 3), repository.conversation.value.last?.upload)
        advanceTimeBy(4_001)

        assertEquals(4, network.started.size)
        assertTrue("one id for every attempt", network.started.all { it.clientTurnId == id })
        assertEquals(AgentUpload.Accepted, repository.conversation.value.last?.upload)
    }

    @Test
    fun afterTheRetriesTheRecordingWaitsTenMinutesForRetry() = runTest {
        val repository = repository()
        network.failures += List(4) { ApiError.Network(IOException("offline")) }
        val command = voice()
        val id = repository.send(command)
        settle()

        val failed = repository.conversation.value.last?.upload as AgentUpload.Failed
        assertTrue(failed.canRetry)
        assertTrue("kept for «Повторити»", command.audio.file.exists())

        repository.retry(id)
        settle()
        assertEquals(AgentUpload.Accepted, repository.conversation.value.last?.upload)
        assertEquals(listOf(id), network.started.map { it.clientTurnId }.distinct())
        assertEquals(5, network.started.size)
    }

    @Test
    fun aRecordingOlderThanTenMinutesCannotBeRetried() = runTest {
        val repository = repository()
        network.failures += List(4) { ApiError.Http(502, null) }
        val command = voice()
        val id = repository.send(command)
        settle()

        now = now.plusSeconds(11 * 60)
        repository.retry(id)
        settle()

        assertEquals(4, network.started.size)
        assertFalse((repository.conversation.value.last?.upload as AgentUpload.Failed).canRetry)
    }

    @Test
    fun refusalsAreNotRetried() = runTest {
        val repository = repository()
        val credits = ApiError.Http(402, Problem(402, "credits_exhausted", "Кредити", "Кредити AI вичерпано."))
        network.failures += credits
        repository.send(AgentCommand.Text("що в мене завтра?"))
        settle()

        assertEquals(1, network.started.size)
        assertEquals(AgentUpload.Failed(credits, canRetry = false), repository.conversation.value.last?.upload)

        val tooLong = ApiError.Http(422, Problem(422, "validation_failed", null, null, mapOf("audio" to listOf("Команда задовга: не більше 60 секунд."))))
        network.failures += tooLong
        repository.send(voice())
        settle()
        assertEquals(AgentUpload.Failed(tooLong, canRetry = false), repository.conversation.value.last?.upload)
    }

    @Test
    fun anotherSignInStartsEmptyAndDeletesTheRecordings() = runTest {
        val repository = repository()
        network.failures += List(4) { ApiError.Network(IOException("offline")) }
        val command = voice()
        repository.send(command)
        settle()

        sessions.state.value = session("k2")
        runCurrent()

        assertTrue(repository.conversation.value.exchanges.isEmpty())
        assertFalse(command.audio.file.exists())
    }

    @Test
    fun clearForgetsTheConversation() = runTest {
        val repository = repository()
        repository.send(AgentCommand.Text("що в мене завтра?"))
        settle()

        repository.clear()

        assertTrue(repository.conversation.value.exchanges.isEmpty())
    }

    private fun session(key: String) = Session(userName = "Олена", tenantName = "Демо", timeZone = ZoneId.of("Europe/Kyiv"), key = key)

    private inner class Sessions : SessionRepository {
        val state = MutableStateFlow<Session?>(session("k1"))
        override val session: Flow<Session?> = state

        override suspend fun login(phone: String, code: String): ApiResult<Session> = error("not used")

        override suspend fun refreshProfile(): ApiResult<Unit> = error("not used")

        override suspend fun logout() = error("not used")
    }

    /** POST /agent/turns answers 202 `queued`, or the next of [failures]. */
    private class AgentNetwork : AgentNetworkDataSource {
        val started = mutableListOf<NewAgentTurn>()
        val failures = ArrayDeque<ApiError>()

        override suspend fun startTurn(turn: NewAgentTurn): ApiResult<AgentTurn> {
            started += turn
            failures.removeFirstOrNull()?.let { return ApiResult.Failure(it) }
            return ApiResult.Success(AgentTurn("t-${turn.clientTurnId}", turn.clientTurnId, AgentTurnStatus.Queued, turn.command.input))
        }

        override suspend fun turn(id: String): ApiResult<AgentTurn> = error("not used")

        override suspend fun cancelTurn(id: String): ApiResult<AgentTurn> = error("not used")

        override suspend fun plan(id: String): ApiResult<AgentPlan> = error("not used")
    }

    /** Recordings in a temporary directory, their age by the test clock. */
    private inner class TempRecordings : VoiceRecordings {
        private val directory: File = Files.createTempDirectory("voice").toFile()
        private val recordedAt = mutableMapOf<String, Instant>()

        fun record(): File = newFile().apply { writeBytes(byteArrayOf(0, 0, 0, 24)) }

        override fun newFile(): File = File(directory, "${recordedAt.size}.m4a").also { recordedAt[it.name] = now }

        override fun delete(file: File) {
            file.delete()
        }

        override fun isKept(file: File, now: Instant): Boolean =
            file.isFile && recordedAt.getValue(file.name).plus(VoiceRecordings.KEEP).isAfter(now)

        override fun purgeExpired(now: Instant) = Unit

        override fun clear() {
            directory.listFiles()?.forEach(File::delete)
        }
    }
}
