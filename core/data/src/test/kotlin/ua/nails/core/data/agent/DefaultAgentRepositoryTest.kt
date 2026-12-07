package ua.nails.core.data.agent

import java.io.File
import java.io.IOException
import java.nio.file.Files
import java.time.Clock
import java.time.Instant
import java.time.ZoneId
import java.time.ZoneOffset
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.launch
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.put
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.data.SessionRepository
import ua.nails.core.data.refresh.RefreshCoordinator
import ua.nails.core.data.refresh.RefreshReason
import ua.nails.core.data.refresh.RefreshSignal
import ua.nails.core.datastore.AgentConversationStore
import ua.nails.core.datastore.StoredAgentConversation
import ua.nails.core.datastore.StoredAgentExchange
import ua.nails.core.model.AgentCard
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentContext
import ua.nails.core.model.AgentInput
import ua.nails.core.model.AgentPlan
import ua.nails.core.model.AgentTurn
import ua.nails.core.model.AgentTurnError
import ua.nails.core.model.AgentTurnStatus
import ua.nails.core.model.NewAgentTurn
import ua.nails.core.model.PlanEdit
import ua.nails.core.model.RecordedAudio
import ua.nails.core.model.Session
import ua.nails.core.network.AgentNetworkDataSource
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.Problem
import ua.nails.core.network.ProblemCode

/**
 * Commands on their way to POST /agent/turns (plan 1.6.1: retries with the same id, «Повторити», 10 minutes) and their
 * turns (plan 1.6.2: events by turn id, early events, GET when quiet or back from the background, the plan's card,
 * cancelling, the conversation after Android closed the app).
 */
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
    private val events = AgentEvents()
    private val refreshes = Refreshes()
    private val store = MemoryStore()

    private fun TestScope.repository(): DefaultAgentRepository =
        DefaultAgentRepository(network, recordings, sessions, events, refreshes, store, clock, backgroundScope).also { runCurrent() }

    /** Every retry pause is over (the repository runs in `backgroundScope`, which `advanceUntilIdle` skips). */
    private fun TestScope.settle() = advanceTimeBy(60_000)

    private fun voice(): AgentCommand.Voice =
        AgentCommand.Voice(RecordedAudio(recordings.record(), 4_200), AgentContext(screen = AgentContext.SCREEN_TODAY))

    private fun event(type: String, data: String) = events.onRealtimeEvent(type, data)

    private fun DefaultAgentRepository.last() = conversation.value.exchanges.last()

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
        val exchange = repository.last()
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
        assertEquals(AgentUpload.Sending(attempt = 1), repository.last().upload)
        advanceTimeBy(1_001)
        assertEquals(AgentUpload.Sending(attempt = 2), repository.last().upload)
        advanceTimeBy(2_001)
        assertEquals(AgentUpload.Sending(attempt = 3), repository.last().upload)
        advanceTimeBy(4_001)

        assertEquals(4, network.started.size)
        assertTrue("one id for every attempt", network.started.all { it.clientTurnId == id })
        assertEquals(AgentUpload.Accepted, repository.last().upload)
    }

    @Test
    fun afterTheRetriesTheRecordingWaitsTenMinutesForRetry() = runTest {
        val repository = repository()
        network.failures += List(4) { ApiError.Network(IOException("offline")) }
        val command = voice()
        val id = repository.send(command)
        settle()

        val failed = repository.last().upload as AgentUpload.Failed
        assertTrue(failed.canRetry)
        assertTrue("kept for «Повторити»", command.audio.file.exists())

        repository.retry(id)
        settle()
        assertEquals(AgentUpload.Accepted, repository.last().upload)
        assertEquals(listOf(id), network.started.map { it.clientTurnId }.distinct())
        assertEquals(5, network.started.size)
    }

    @Test
    fun aRecordingOlderThanTenMinutesCannotBeRetried() = runTest {
        val repository = repository()
        network.failures += List(4) { ApiError.Http(502, null) }
        val id = repository.send(voice())
        settle()

        now = now.plusSeconds(11 * 60)
        repository.retry(id)
        settle()

        assertEquals(4, network.started.size)
        assertFalse((repository.last().upload as AgentUpload.Failed).canRetry)
    }

    @Test
    fun refusalsAreNotRetried() = runTest {
        val repository = repository()
        val credits = ApiError.Http(402, Problem(402, "credits_exhausted", "Кредити", "Кредити AI вичерпано."))
        network.failures += credits
        repository.send(AgentCommand.Text("що в мене завтра?"))
        settle()

        assertEquals(1, network.started.size)
        assertEquals(AgentUpload.Failed(credits, canRetry = false), repository.last().upload)
    }

    @Test
    fun eventsOfTheTurnBuildTheResultAndOthersAreDropped() = runTest {
        val repository = repository()
        val id = repository.send(voice())
        runCurrent()
        val turnId = "t-$id"

        event("turn.accepted", """{"turn_id":"$turnId","status":"transcribing"}""")
        event("turn.status", """{"turn_id":"another-turn","text":"Чуже"}""")
        event("turn.transcript", """{"turn_id":"$turnId","text":"запиши Лену на 15","low_confidence_spans":[],"stt_model":"x","fallback_used":false}""")
        event("turn.status", """{"turn_id":"$turnId","text":"Шукаю клієнток «Лена»…"}""")
        runCurrent()
        assertEquals(AgentTurnStatus.Transcribing, repository.last().turn?.status)
        assertEquals("запиши Лену на 15", repository.last().turn?.transcript)
        assertEquals("Шукаю клієнток «Лена»…", repository.last().progress)

        event("turn.plan", """{"turn_id":"$turnId","plan_id":"p1","version":1,"card":{"card_schema":1,"kind":"plan","plan_id":"p1","version":1,"status":"proposed","title":"Новий запис","items":[]}}""")
        event("turn.message", """{"turn_id":"$turnId","text":"Перевірте картку."}""")
        event("turn.completed", """{"turn_id":"$turnId","status":"completed"}""")
        event("turn.status", """{"turn_id":"$turnId","text":"Запізнілий статус"}""")
        runCurrent()

        val exchange = repository.last()
        assertEquals(AgentTurnStatus.Completed, exchange.turn?.status)
        assertEquals("p1", exchange.turn?.planId)
        assertEquals("Новий запис", exchange.plan?.card?.title)
        assertEquals("Перевірте картку.", exchange.turn?.message)
        assertNull("a finished turn takes no more progress", exchange.progress)
        assertTrue(exchange.isSettled)
        assertTrue("no GET while events come", network.reads.isEmpty())

        // The plan confirmed or rejected on another device.
        event("plan.executed", """{"plan_id":"p1","card":{"card_schema":1,"kind":"plan","plan_id":"p1","version":2,"status":"executed","items":[]}}""")
        runCurrent()
        assertEquals("executed", repository.last().plan?.status)
    }

    @Test
    fun eventsBeforeTheAnswerToTheUploadAreNotLost() = runTest {
        val repository = repository()
        network.hold = true
        val id = repository.send(AgentCommand.Text("що в мене завтра?"))
        runCurrent()

        // The queue worker was faster than the 202 reaching the phone.
        event("turn.accepted", """{"turn_id":"t-$id","status":"running"}""")
        event("turn.message", """{"turn_id":"t-$id","text":"Завтра три записи."}""")
        event("turn.completed", """{"turn_id":"t-$id","status":"completed"}""")
        runCurrent()
        network.release()
        runCurrent()

        assertEquals(AgentTurnStatus.Completed, repository.last().turn?.status)
        assertEquals("Завтра три записи.", repository.last().turn?.message)
    }

    @Test
    fun aQuietTurnIsReadFromTheServerAndItsPlanCardToo() = runTest {
        val repository = repository()
        val id = repository.send(AgentCommand.Text("запиши Лену на 15"))
        runCurrent()
        // No stream (in the background, or the hub is down): the server says the turn is done, with a plan.
        network.turns["t-$id"] = AgentTurn("t-$id", id, AgentTurnStatus.Completed, AgentInput.Text, transcript = "запиши Лену на 15", message = "Перевірте картку.", planId = "p9")

        advanceTimeBy(AgentRepository.POLL_MS + 1)
        runCurrent()

        assertEquals(listOf("t-$id"), network.reads)
        assertEquals(listOf("p9"), network.planReads)
        val exchange = repository.last()
        assertEquals(AgentTurnStatus.Completed, exchange.turn?.status)
        assertEquals("p9", exchange.plan?.id)
        assertTrue(exchange.isSettled)

        advanceTimeBy(30_000)
        assertEquals("a settled turn is not asked again", 1, network.reads.size)
    }

    @Test
    fun backToTheForegroundEveryUnfinishedTurnIsReadAtOnce() = runTest {
        val repository = repository()
        val id = repository.send(AgentCommand.Text("що в мене завтра?"))
        runCurrent()
        event("turn.status", """{"turn_id":"t-$id","text":"Думаю…"}""")
        runCurrent()
        network.turns["t-$id"] = AgentTurn("t-$id", id, AgentTurnStatus.Failed, AgentInput.Text, error = AgentTurnError("turn_timeout", "Помічник не встиг відповісти."))

        refreshes.signals.emit(RefreshSignal(RefreshReason.Foreground))
        runCurrent()

        assertEquals(listOf("t-$id"), network.reads)
        assertEquals("turn_timeout", repository.last().turn?.error?.code)
        assertNull(repository.last().progress)
    }

    @Test
    fun aGetThatIsOlderThanTheEventsDoesNotTakeTheTurnBack() = runTest {
        val repository = repository()
        val id = repository.send(AgentCommand.Text("що в мене завтра?"))
        runCurrent()
        event("turn.completed", """{"turn_id":"t-$id","status":"completed"}""")
        runCurrent()

        assertEquals(
            AgentTurnStatus.Completed,
            repository.last().withServerTurn(AgentTurn("t-$id", id, AgentTurnStatus.Running, AgentInput.Text)).turn?.status,
        )
    }

    @Test
    fun cancellingARunningTurn() = runTest {
        val repository = repository()
        val id = repository.send(AgentCommand.Text("що в мене завтра?"))
        runCurrent()

        repository.cancel(id)
        runCurrent()

        assertEquals(listOf("t-$id"), network.cancelled)
        assertEquals(AgentTurnStatus.Cancelled, repository.last().turn?.status)
        assertTrue(repository.last().isSettled)
    }

    @Test
    fun aNewCommandAsksAboutTheOlderRunningTurn() = runTest {
        val repository = repository()
        val first = repository.send(AgentCommand.Text("що в мене завтра?"))
        runCurrent()
        // The server cancels a running turn without a plan when a new command comes (8.5.1).
        network.turns["t-$first"] = AgentTurn("t-$first", first, AgentTurnStatus.Cancelled, AgentInput.Text)

        repository.send(AgentCommand.Text("запиши Лену на 15"))
        runCurrent()

        assertEquals(AgentTurnStatus.Cancelled, repository.conversation.value.exchanges.first().turn?.status)
    }

    @Test
    fun afterAndroidClosedTheAppTheConversationComesBack() = runTest {
        val before = repository()
        val asked = before.send(AgentCommand.Text("що в мене завтра?", AgentContext(screen = AgentContext.SCREEN_TODAY)))
        runCurrent()
        network.failures += List(4) { ApiError.Network(IOException("offline")) }
        val recorded = voice()
        val lost = before.send(recorded)
        settle()
        assertEquals(asked, store.state.exchanges.first().clientTurnId)
        assertEquals("t-$asked", store.state.exchanges.first().turnId)

        // A new process: the same sign-in, the turn finished meanwhile.
        network.turns["t-$asked"] = AgentTurn("t-$asked", asked, AgentTurnStatus.Completed, AgentInput.Text, message = "Завтра три записи.")
        val after = DefaultAgentRepository(network, recordings, sessions, events, refreshes, store, clock, backgroundScope)
        runCurrent()

        val restored = after.conversation.value.exchanges
        assertEquals(listOf(asked, lost), restored.map { it.clientTurnId })
        assertEquals("Завтра три записи.", restored.first().turn?.message)
        assertEquals(AgentContext(screen = AgentContext.SCREEN_TODAY), restored.first().command.context)
        assertEquals("the recording is still on the device", AgentUpload.Interrupted(canRetry = true), restored.last().upload)

        after.retry(lost)
        settle()
        assertEquals(AgentUpload.Accepted, after.conversation.value.exchanges.last().upload)
        assertEquals("the same id after the restart", lost, network.started.last().clientTurnId)
    }

    @Test
    fun anOldConversationOrAnotherAccountsIsNotRestored() = runTest {
        store.state = StoredAgentConversation(owner = "k1", exchanges = listOf(
            StoredAgentExchange(clientTurnId = "old", createdAt = now.minusSeconds(16 * 60).toString(), input = "text", turnId = "t-old", text = "давно"),
        ))
        assertTrue(repository().conversation.value.exchanges.isEmpty())

        store.state = StoredAgentConversation(owner = "someone-else", exchanges = listOf(
            StoredAgentExchange(clientTurnId = "x", createdAt = now.toString(), input = "text", turnId = "t-x", text = "чуже"),
        ))
        assertTrue(repository().conversation.value.exchanges.isEmpty())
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
        runCurrent()

        assertTrue(repository.conversation.value.exchanges.isEmpty())
        assertTrue(store.state.exchanges.isEmpty())
    }

    /** A command whose turn gave plan [planId] with two items, the second switched off, as `turn.plan` brings it. */
    private fun TestScope.planned(repository: DefaultAgentRepository, planId: String = "p1", version: Long = 1): String {
        val id = repository.send(AgentCommand.Text("відміни всі мої записи на завтра"))
        runCurrent()
        event(
            "turn.plan",
            """{"turn_id":"t-$id","plan_id":"$planId","version":$version,"card":{"card_schema":1,"kind":"plan","plan_id":"$planId",
              "version":$version,"status":"proposed","title":"Скасувати 2 записи","items":[
              {"seq":1,"type":"cancel_appointment","status":"ok","enabled":true,"blocks":[]},
              {"seq":2,"type":"set_day_off","status":"ok","enabled":false,"blocks":[]}]}}""",
        )
        event("turn.completed", """{"turn_id":"t-$id","status":"completed"}""")
        runCurrent()
        return id
    }

    private fun stale(planId: String, version: Long, status: String = "proposed") = ApiResult.Failure(
        ApiError.Http(
            409,
            Problem(
                409, ProblemCode.PLAN_STALE, "План уже змінився.", "Від показу картки щось змінилося — перегляньте оновлену картку.",
                extensions = buildJsonObject {
                    put("card", buildJsonObject {
                        put("kind", "plan")
                        put("plan_id", planId)
                        put("version", version)
                        put("status", status)
                        put("title", "Свіжа картка")
                    })
                },
            ),
        ),
    )

    @Test
    fun anEditGoesWithTheShownVersionAndItsAnswerIsTheCard() = runTest {
        val repository = repository()
        val id = planned(repository)
        network.planAnswers += ApiResult.Success(AgentPlan("p1", "proposed", 2, AgentCard(kind = "plan", planId = "p1", version = 2, title = "Друга версія")))

        repository.editPlan(id, 2, PlanEdit.Toggle("enabled", true))
        assertEquals("busy while the server checks the plan", PlanAction.Edit, repository.last().planAction)
        repository.editPlan(id, 1, PlanEdit.Toggle("enabled", false))
        runCurrent()

        assertEquals("one action at a time", listOf("edit p1 2 v1 Toggle(key=enabled, value=true)"), network.planCalls)
        assertEquals("Друга версія", repository.last().plan?.card?.title)
        assertNull(repository.last().planAction)
        assertNull(repository.last().planProblem)
    }

    @Test
    fun aPlanChangedMeanwhileShowsItsFreshCard() = runTest {
        val repository = repository()
        val id = planned(repository)
        network.planAnswers += stale("p1", 3)

        repository.editPlan(id, 1, PlanEdit.Select("client", "c2"))
        runCurrent()

        val exchange = repository.last()
        assertEquals(3L, exchange.plan?.version)
        assertEquals("Свіжа картка", exchange.plan?.card?.title)
        assertEquals(PlanProblem.Changed("Від показу картки щось змінилося — перегляньте оновлену картку."), exchange.planProblem)
        assertTrue("the card came with the answer", network.planReads.isEmpty())
    }

    @Test
    fun aConfirmationTakesTheSwitchedOnItemsAndKeepsItsKeyForRetries() = runTest {
        val repository = repository()
        val id = planned(repository)
        network.planAnswers += List(2) { ApiResult.Failure(ApiError.Network(IOException("broken"))) }
        val executions = mutableListOf<PlanExecution>()
        backgroundScope.launch { repository.executions.collect(executions::add) }
        runCurrent()

        repository.confirmPlan(id)
        settle()

        assertEquals(List(3) { "confirm p1 v1 [1]" }, network.planCalls)
        assertEquals("the same key for a retry of the same tap", 1, network.confirmKeys.distinct().size)
        val exchange = repository.last()
        assertEquals("executed", exchange.plan?.status)
        assertNull(exchange.planAction)
        assertEquals(listOf(PlanExecution(id, "p1", "Готово")), executions)

        // A late event of an edit made before the confirmation does not bring the buttons back.
        event("plan.updated", """{"plan_id":"p1","card":{"kind":"plan","plan_id":"p1","version":1,"status":"proposed","items":[]}}""")
        runCurrent()
        assertEquals("executed", repository.last().plan?.status)
    }

    @Test
    fun aNewTapIsANewKeyAndARefusalSaysWhy() = runTest {
        val repository = repository()
        val id = planned(repository)
        val unresolved = Problem(422, "validation_failed", "Перевірте введені дані.", null, fieldErrors = mapOf("item_seqs" to listOf("Спершу оберіть клієнтку чи інший час у пунктах з позначкою.")))
        network.planAnswers += ApiResult.Failure(ApiError.Http(422, unresolved))

        repository.confirmPlan(id)
        runCurrent()
        assertEquals(PlanProblem.Refused("Спершу оберіть клієнтку чи інший час у пунктах з позначкою."), repository.last().planProblem)
        assertEquals("the card is read again", listOf("p1"), network.planReads)

        repository.confirmPlan(id)
        runCurrent()
        assertEquals(2, network.confirmKeys.distinct().size)
        assertNull(repository.last().planProblem)
    }

    @Test
    fun aConfirmationWithoutConnectionChangesNothingOnScreen() = runTest {
        val repository = repository()
        val id = planned(repository)
        network.planAnswers += List(4) { ApiResult.Failure(ApiError.Network(IOException("offline"))) }

        repository.confirmPlan(id)
        settle()

        val exchange = repository.last()
        assertEquals("proposed", exchange.plan?.status)
        assertTrue((exchange.planProblem as PlanProblem.Failed).error is ApiError.Network)
        assertEquals(PlanAction.Confirm, (exchange.planProblem as PlanProblem.Failed).action)
    }

    @Test
    fun undoPutsThePlanBackAndAConflictExplains() = runTest {
        val repository = repository()
        val id = planned(repository)
        repository.confirmPlan(id)
        runCurrent()
        network.plans["p1"] = AgentPlan("p1", "reverted", 1, AgentCard(kind = "plan", planId = "p1", version = 1, status = "reverted"))

        repository.undoPlan(id)
        runCurrent()

        assertEquals(listOf("confirm p1 v1 [1]", "undo p1"), network.planCalls)
        assertEquals("reverted", repository.last().plan?.status)

        // Another executed plan: the server refuses with its words and the undo plan's card, which is not this plan.
        val other = planned(repository, planId = "p2")
        repository.confirmPlan(other)
        runCurrent()
        val refusal = Problem(
            409, ProblemCode.UNDO_CONFLICT, "Відкотити не вдалося.", "Запис уже змінили після дії — повертати не буду.",
            extensions = buildJsonObject {
                put("undo_reason", "conflict")
                put("card", buildJsonObject {
                    put("kind", "plan")
                    put("plan_id", "undo-plan")
                    put("origin", "undo")
                    put("title", "Повернути як було")
                })
            },
        )
        network.planAnswers += ApiResult.Failure(ApiError.Http(409, refusal))
        repository.undoPlan(other)
        runCurrent()

        val problem = repository.last().planProblem as PlanProblem.UndoRefused
        assertEquals("Запис уже змінили після дії — повертати не буду.", problem.detail)
        assertEquals("undo-plan", problem.card?.planId)
        assertEquals("p2", repository.last().plan?.id)
        assertEquals("executed", repository.last().plan?.status)
    }

    @Test
    fun rejectingAndANewPlanClosingTheOlderOne() = runTest {
        val repository = repository()
        val first = planned(repository, planId = "p1")
        network.plans["p1"] = AgentPlan("p1", "superseded", 1, AgentCard(kind = "plan", planId = "p1", status = "superseded"))

        // The next command refines the open plan: the server marks the older one superseded without an event.
        val second = planned(repository, planId = "p2")
        assertEquals("superseded", repository.conversation.value.exchanges.first { it.clientTurnId == first }.plan?.status)

        repository.rejectPlan(second)
        runCurrent()
        assertEquals("rejected", repository.last().plan?.status)
        assertEquals(listOf("reject p2"), network.planCalls)
    }

    private fun session(key: String) = Session(userName = "Олена", tenantName = "Демо", timeZone = ZoneId.of("Europe/Kyiv"), key = key)

    private inner class Sessions : SessionRepository {
        val state = MutableStateFlow<Session?>(session("k1"))
        override val session: Flow<Session?> = state

        override suspend fun login(phone: String, code: String): ApiResult<Session> = error("not used")

        override suspend fun refreshProfile(): ApiResult<Unit> = error("not used")

        override suspend fun logout() = error("not used")
    }

    private class Refreshes : RefreshCoordinator {
        override val signals = MutableSharedFlow<RefreshSignal>()

        override fun onRealtimeEvent(type: String, data: String?) = Unit

        override fun onRealtimeResumed() = Unit

        override fun onPushRefresh() = Unit
    }

    private class MemoryStore : AgentConversationStore {
        var state = StoredAgentConversation()

        override suspend fun read(): StoredAgentConversation = state

        override suspend fun save(conversation: StoredAgentConversation) {
            state = conversation
        }

        override suspend fun clear() {
            state = StoredAgentConversation()
        }
    }

    /** POST /agent/turns answers 202 `queued` (or the next of [failures]); GET gives [turns], else the turn as it was. */
    private class AgentNetwork : AgentNetworkDataSource {
        val started = mutableListOf<NewAgentTurn>()
        val failures = ArrayDeque<ApiError>()
        val turns = mutableMapOf<String, AgentTurn>()
        val reads = mutableListOf<String>()
        val planReads = mutableListOf<String>()
        val cancelled = mutableListOf<String>()
        var hold = false
        private val held = CompletableDeferred<Unit>()

        fun release() = held.complete(Unit)

        override suspend fun startTurn(turn: NewAgentTurn): ApiResult<AgentTurn> {
            started += turn
            if (hold) held.await()
            failures.removeFirstOrNull()?.let { return ApiResult.Failure(it) }
            return ApiResult.Success(AgentTurn("t-${turn.clientTurnId}", turn.clientTurnId, AgentTurnStatus.Queued, turn.command.input))
        }

        override suspend fun turn(id: String): ApiResult<AgentTurn> {
            reads += id
            return turns[id]?.let { ApiResult.Success(it) } ?: ApiResult.Success(AgentTurn(id, id.removePrefix("t-"), AgentTurnStatus.Running, AgentInput.Text))
        }

        override suspend fun cancelTurn(id: String): ApiResult<AgentTurn> {
            cancelled += id
            return ApiResult.Success(AgentTurn(id, id.removePrefix("t-"), AgentTurnStatus.Cancelled, AgentInput.Text))
        }

        override suspend fun plan(id: String): ApiResult<AgentPlan> {
            planReads += id
            plans[id]?.let { return ApiResult.Success(it) }
            return ApiResult.Success(AgentPlan(id, "proposed", 1, AgentCard(kind = AgentCard.KIND_PLAN, planId = id, title = "План")))
        }

        /** GET /agent/plans/{id} answers; the default — a proposed plan v1. */
        val plans = mutableMapOf<String, AgentPlan>()

        /** Plan calls as they came: `edit p1 1 v1 Select(…)`, `confirm p1 v1 [1, 2] <key>`, `reject p1`, `undo p1`. */
        val planCalls = mutableListOf<String>()
        val confirmKeys = mutableListOf<String>()

        /** The next answers of the plan calls (a plan or a failure); without one an edit or confirm bumps the plan. */
        val planAnswers = ArrayDeque<ApiResult<AgentPlan>>()

        override suspend fun editPlanItem(planId: String, seq: Int, version: Long, edit: PlanEdit): ApiResult<AgentPlan> {
            planCalls += "edit $planId $seq v$version $edit"
            return planAnswers.removeFirstOrNull() ?: ApiResult.Success(AgentPlan(planId, "proposed", version + 1, AgentCard(kind = AgentCard.KIND_PLAN, planId = planId, version = version + 1)))
        }

        override suspend fun confirmPlan(planId: String, version: Long, itemSeqs: List<Int>?, idempotencyKey: String): ApiResult<AgentPlan> {
            planCalls += "confirm $planId v$version $itemSeqs"
            confirmKeys += idempotencyKey
            return planAnswers.removeFirstOrNull() ?: ApiResult.Success(AgentPlan(planId, "executed", version, AgentCard(kind = AgentCard.KIND_PLAN, planId = planId, version = version, status = "executed", title = "Готово")))
        }

        override suspend fun rejectPlan(planId: String): ApiResult<AgentPlan> {
            planCalls += "reject $planId"
            return planAnswers.removeFirstOrNull() ?: ApiResult.Success(AgentPlan(planId, "rejected", 1, AgentCard(kind = AgentCard.KIND_PLAN, planId = planId, status = "rejected")))
        }

        override suspend fun undoPlan(planId: String): ApiResult<AgentPlan> {
            planCalls += "undo $planId"
            return planAnswers.removeFirstOrNull() ?: ApiResult.Success(AgentPlan("undo-$planId", "executed", 1, AgentCard(kind = AgentCard.KIND_PLAN, planId = "undo-$planId", origin = "undo")))
        }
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
