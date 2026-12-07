package ua.nails.core.data

import androidx.room3.Room
import androidx.test.core.app.ApplicationProvider
import java.time.Clock
import java.time.Instant
import java.time.OffsetDateTime
import java.time.ZoneOffset
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.JsonObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import ua.nails.core.datastore.StoredShareLinks
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import ua.nails.core.database.NailsCacheDatabase
import ua.nails.core.model.Client
import ua.nails.core.model.ClientMerge
import ua.nails.core.model.MergedClient
import ua.nails.core.model.Page
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult
import ua.nails.core.network.Problem
import ua.nails.core.network.ProblemCode
import ua.nails.core.data.calendar.InMemorySlotsStore
import ua.nails.core.datastore.StoredSlotsState

/**
 * Merges done on this device are kept (real Room 3 in memory, Robolectric SDK 36) so the card of the client that
 * stayed can offer «Роз'єднати» later; the record goes when the merge is undone, when the server no longer knows it,
 * or on sign-out with the rest of the account's cache.
 */
@RunWith(RobolectricTestRunner::class)
@Config(application = android.app.Application::class)
class DefaultClientsRepositoryTest {
    private val network = FakeClientsNetwork()
    private val clock = Clock.fixed(Instant.parse("2026-12-07T08:00:00Z"), ZoneOffset.UTC)
    private lateinit var db: NailsCacheDatabase
    private lateinit var repository: DefaultClientsRepository

    private val olena = Client(id = "c1", displayName = "Олена", phone = "+380671234567", notes = null, version = 1)
    private val lena = Client(id = "c2", displayName = "Лена", phone = "+380671112233", notes = null, version = 1)

    @Before
    fun setUp() {
        db = Room.inMemoryDatabaseBuilder(ApplicationProvider.getApplicationContext(), NailsCacheDatabase::class.java).build()
        repository = DefaultClientsRepository(network, db.clientMergeDao(), clock)
    }

    @After
    fun tearDown() = db.close()

    @Test
    fun mergeIsRememberedForTheClientThatStayedAndGoesWhenUndone() = runTest {
        val merged = repository.merge(lena, "c1")
        assertTrue(merged is ApiResult.Success)

        val records = repository.observeMergesInto("c1").first()
        assertEquals(
            listOf(MergedClient("m1", "c1", "c2", "Лена", "+380671112233", Instant.parse("2026-12-07T10:00:00+02:00"))),
            records,
        )
        assertTrue(repository.observeMergesInto("c2").first().isEmpty())

        assertTrue(repository.revertMerge("m1") is ApiResult.Success)
        assertTrue(repository.observeMergesInto("c1").first().isEmpty())
    }

    @Test
    fun refusedRevertKeepsTheRecordUnknownMergeDropsIt() = runTest {
        repository.merge(lena, "c1")
        network.revertFailure = ApiError.Http(
            422,
            Problem(422, ProblemCode.VALIDATION_FAILED, null, null, mapOf("merge" to listOf("…")), JsonObject(emptyMap())),
        )
        repository.revertMerge("m1")
        assertEquals("the master may fix it and try again", 1, repository.observeMergesInto("c1").first().size)

        network.revertFailure = ApiError.Http(404, null)
        repository.revertMerge("m1")
        assertTrue(repository.observeMergesInto("c1").first().isEmpty())
    }

    @Test
    fun forgetAndSignOutClearTheLocalRecords() = runTest {
        repository.merge(lena, "c1")
        repository.forgetMerge("m1")
        assertTrue(repository.observeMergesInto("c1").first().isEmpty())

        repository.merge(lena, "c1")
        val shareLinks = InMemoryShareLinksStore()
        shareLinks.save(StoredShareLinks("k1", "https://example.ua/demo/book?src=link", "q", "i", "l", "c"))
        val slots = InMemorySlotsStore()
        slots.update { StoredSlotsState(owner = "k1") }
        val recordings = object : ua.nails.core.data.agent.VoiceRecordings {
            var cleared = false
            override fun newFile() = error("not used")
            override fun delete(file: java.io.File) = Unit
            override fun isKept(file: java.io.File, now: java.time.Instant) = false
            override fun purgeExpired(now: java.time.Instant) = Unit
            override fun clear() {
                cleared = true
            }
        }
        val agent = object : ua.nails.core.datastore.AgentConversationStore {
            var state = ua.nails.core.datastore.StoredAgentConversation(owner = "k1")
            override suspend fun read() = state
            override suspend fun save(conversation: ua.nails.core.datastore.StoredAgentConversation) {
                state = conversation
            }
            override suspend fun clear() {
                state = ua.nails.core.datastore.StoredAgentConversation()
            }
        }
        CacheAccountDataCleaner(db.calendarCacheDao(), db.clientMergeDao(), shareLinks, slots, recordings, agent).clear()
        assertTrue(repository.observeMergesInto("c1").first().isEmpty())
        assertNull("the last links of «Поділитись» go with the account (plan 1.4.10)", shareLinks.links.first())
        assertNull("the widget's slots go with the account (plan 1.4.13)", slots.state.first().owner)
        assertTrue("voice commands still on the device go with the account (plan 1.6.1)", recordings.cleared)
        assertNull("the assistant's conversation goes with the account (plan 1.6.2)", agent.state.owner)
    }

    @Test
    fun oneLetterIsNotASearch() = runTest {
        repository.clients("О", blockedOnly = false, cursor = null)
        repository.clients(" Ол ", blockedOnly = true, cursor = null)

        assertNull(network.queries[0])
        assertEquals("Ол", network.queries[1])
    }

    private inner class FakeClientsNetwork : UnusedNetwork() {
        var revertFailure: ApiError? = null
        val queries = mutableListOf<String?>()

        override suspend fun clients(query: String?, blockedOnly: Boolean, cursor: String?, pageSize: Int): ApiResult<Page<Client>> {
            queries += query
            return ApiResult.Success(Page(emptyList(), null))
        }

        override suspend fun mergeClients(fromId: String, intoId: String): ApiResult<ClientMerge> =
            ApiResult.Success(ClientMerge("m1", fromId, intoId, OffsetDateTime.parse("2026-12-07T10:00:00+02:00"), null, lena, olena))

        override suspend fun revertClientMerge(mergeId: String): ApiResult<ClientMerge> =
            revertFailure?.let { ApiResult.Failure(it) }
                ?: ApiResult.Success(ClientMerge(mergeId, "c2", "c1", null, OffsetDateTime.parse("2026-12-07T11:00:00+02:00"), lena, olena))
    }
}
