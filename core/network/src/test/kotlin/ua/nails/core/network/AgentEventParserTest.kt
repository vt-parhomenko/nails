package ua.nails.core.network

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.core.model.AgentCard
import ua.nails.core.model.AgentEvent
import ua.nails.core.model.AgentTurnStatus

/**
 * Agent events as the hub sent them (plan 1.6.2): `server-v0/agent_events.txt` is the raw SSE stream of a local
 * server on the AI stub (README there) — text and voice turns, an answer, plans, a failure, `plan.updated`,
 * `plan.executed` and a `calendar.changed` between them.
 */
class AgentEventParserTest {
    private val stream: List<Pair<String, String>> by lazy {
        val raw = requireNotNull(javaClass.classLoader?.getResource("server-v0/agent_events.txt")).readText()
        raw.split("\n\n").mapNotNull { block ->
            val lines = block.lines()
            val type = lines.firstOrNull { it.startsWith("event: ") }?.removePrefix("event: ") ?: return@mapNotNull null
            val data = lines.filter { it.startsWith("data: ") }.joinToString("\n") { it.removePrefix("data: ") }
            type to data
        }
    }

    private val events: List<AgentEvent> by lazy { stream.mapNotNull { (type, data) -> AgentEventParser.parse(type, data) } }

    @Test
    fun everyAgentEventOfTheStreamIsRead() {
        val agentTypes = stream.count { (type, _) -> type.startsWith("turn.") || type.startsWith("plan.") }
        assertEquals("nothing of the agent is lost", agentTypes, events.size)
        assertNull("calendar events are not the agent's", AgentEventParser.parse("calendar.changed", """{"from":"2026-12-07","to":"2026-12-07"}"""))
    }

    @Test
    fun aVoiceTurnFromAcceptedToCompleted() {
        val turnId = "01a24f30-b4da-7d37-b327-6dc34a3a8e13"
        val turn = events.filterIsInstance<AgentEvent.OfTurn>().filter { it.turnId == turnId }

        assertEquals(AgentEvent.Accepted(turnId, AgentTurnStatus.Transcribing), turn.first())
        assertEquals(AgentEvent.Status(turnId, "Розпізнаю команду…"), turn[1])
        assertEquals(AgentEvent.Transcript(turnId, "відміни всі мої записи на завтра, я захворіла"), turn[2])
        assertTrue(turn.any { it is AgentEvent.Status })
        val plan = turn.filterIsInstance<AgentEvent.Plan>().single().plan
        assertEquals("proposed", plan.status)
        assertTrue(plan.card.isPlan)
        assertTrue(plan.card.items.isNotEmpty())
        assertEquals(
            AgentEvent.Message(turnId, "Пропоную скасувати записи на завтра, закрити день і написати клієнткам — перевірте картку й підтвердьте."),
            turn[turn.size - 2],
        )
        assertEquals(AgentEvent.Completed(turnId), turn.last())
    }

    @Test
    fun answersFailuresAndPlanChanges() {
        val answer = events.filterIsInstance<AgentEvent.Answer>().single()
        assertEquals(AgentCard.KIND_ANSWER, answer.card.kind)
        assertEquals("Ср, 9 грудня, після 13:00", answer.card.title)

        val failed = events.filterIsInstance<AgentEvent.Failed>().single()
        assertEquals("turn_budget_exceeded", failed.error.code)
        assertEquals("Команда вийшла задовгою — спробуйте розбити на частини.", failed.error.message)

        val changes = events.filterIsInstance<AgentEvent.PlanChanged>()
        assertEquals(listOf(false, true), changes.map { it.executed })
        assertEquals("rejected", changes.first().card.status)
        assertEquals("executed", changes.last().card.status)
    }

    @Test
    fun aClarificationAndBrokenPayloads() {
        assertEquals(
            AgentEvent.Clarification("t1", ua.nails.core.model.AgentClarification("Яку Надію записати?", listOf("Надія Коваль", "Надія Шевчук"))),
            AgentEventParser.parse("turn.clarification", """{"turn_id":"t1","question":"Яку Надію записати?","options":["Надія Коваль","Надія Шевчук",""]}"""),
        )
        assertNull(AgentEventParser.parse("turn.status", "not json"))
        assertNull(AgentEventParser.parse("turn.status", """{"text":"no turn"}"""))
        assertNull("a newer event this build does not know", AgentEventParser.parse("turn.thinking", """{"turn_id":"t1"}"""))
    }
}
