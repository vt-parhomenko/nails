package ua.nails.core.model

import java.time.LocalDate
import kotlin.random.Random
import java.util.UUID
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class AgentModelTest {
    @Test
    fun uuid7CarriesTheMillisecondsAndSortsByTime() {
        val random = Random(7)
        val first = Uuid7.next(1_765_094_400_000, random)
        val later = Uuid7.next(1_765_094_400_001, random)

        assertEquals(7, first.version())
        assertEquals(2, first.variant())
        assertEquals(1_765_094_400_000, first.mostSignificantBits ushr 16)
        assertTrue(first.toString() < later.toString())
        assertEquals(first, UUID.fromString(first.toString()))
    }

    @Test
    fun theDayScreenMakesItsDateTheDefaultButTodayDoesNot() {
        val today = LocalDate.of(2026, 12, 7)

        val other = AgentContext.day(today.plusDays(2), today, staffId = "s2")
        assertEquals(AgentContext(screen = "day", date = LocalDate.of(2026, 12, 9), staffId = "s2"), other)

        val now = AgentContext.day(today, today)
        assertEquals("today", now.screen)
        assertNull("the server's own rule for today: not a time that has passed", now.date)
    }

    @Test
    fun unknownStatesOfANewerServer() {
        assertEquals(AgentTurnStatus.Running, AgentTurnStatus.fromApi("thinking"))
        assertTrue(AgentTurnStatus.fromApi("queued").isActive)
        assertEquals(AgentInput.Text, AgentInput.fromApi("telepathy"))
    }
}
