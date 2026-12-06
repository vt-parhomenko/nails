package ua.example.nails.spike

import androidx.room3.Room
import androidx.test.core.app.ApplicationProvider
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.Json
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

@RunWith(RobolectricTestRunner::class)
@Config(sdk = [36], application = android.app.Application::class)
class NoteDaoTest {
    private lateinit var db: NoteDb

    @Before
    fun setUp() {
        db = Room.inMemoryDatabaseBuilder(ApplicationProvider.getApplicationContext(), NoteDb::class.java)
            .build()
    }

    @After
    fun tearDown() = db.close()

    @Test
    fun insertAndObserve() = runTest {
        val dao = db.noteDao()
        dao.insert(Note("a", "перша"))
        dao.insert(Note("b", "друга"))
        assertEquals(2, dao.count())
        assertEquals(listOf("перша", "друга"), dao.observeAll().first().map { it.text })
    }

    @Test
    fun serializationPluginWorks() {
        val json = Json.encodeToString(Note.serializer(), Note("x", "y"))
        assertEquals("""{"id":"x","text":"y"}""", json)
    }
}
