package ua.nails.core.network

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class ProblemParsingTest {
    @Test
    fun ignoresBodiesThatAreNotProblems() {
        assertNull(ErrorMapping.parseProblem(NetworkJson, ""))
        assertNull(ErrorMapping.parseProblem(NetworkJson, "<html></html>"))
        assertNull(ErrorMapping.parseProblem(NetworkJson, "[1,2]"))
        assertNull(ErrorMapping.parseProblem(NetworkJson, """{"message":42}"""))
    }

    @Test
    fun readsStandardAndExtensionMembers() {
        val problem = ErrorMapping.parseProblem(
            NetworkJson,
            """{"type":"https://example.ua/problems/slot-taken","title":"Слот зайнято","status":409,
               "detail":"Оберіть інший час","code":"slot_taken","alternatives":[]}""",
        )!!
        assertEquals(409, problem.status)
        assertEquals("slot_taken", problem.code)
        assertEquals("Слот зайнято", problem.title)
        assertEquals("Оберіть інший час", problem.detail)
        assertEquals(emptyMap<String, List<String>>(), problem.fieldErrors)
    }
}
