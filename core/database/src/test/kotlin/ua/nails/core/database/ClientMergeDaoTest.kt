package ua.nails.core.database

import androidx.room3.Room
import androidx.test.core.app.ApplicationProvider
import app.cash.turbine.test
import kotlinx.coroutines.test.runTest
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** Merges of clients made on this device (architecture 10.15), Room 3 in memory, Robolectric SDK 36. */
@RunWith(RobolectricTestRunner::class)
@Config(application = android.app.Application::class)
class ClientMergeDaoTest {
    private lateinit var db: NailsCacheDatabase
    private lateinit var dao: ClientMergeDao

    @Before
    fun setUp() {
        db = Room.inMemoryDatabaseBuilder(ApplicationProvider.getApplicationContext(), NailsCacheDatabase::class.java).build()
        dao = db.clientMergeDao()
    }

    @After
    fun tearDown() = db.close()

    private fun merge(id: String, into: String, at: Long, from: String = "c-$id") =
        ClientMergeEntity(mergeId = id, intoClientId = into, fromClientId = from, fromName = "Олена $id", fromPhone = null, mergedAt = at)

    @Test
    fun mergesIntoAClientComeNewestFirstAndFollowChanges() = runTest {
        dao.observeInto("keep").test {
            assertEquals(emptyList<ClientMergeEntity>(), awaitItem())

            dao.insert(merge("m1", into = "keep", at = 1_000))
            assertEquals(listOf("m1"), awaitItem().map { it.mergeId })

            dao.insert(merge("m2", into = "keep", at = 2_000))
            assertEquals(listOf("m2", "m1"), awaitItem().map { it.mergeId })

            dao.delete("m2")
            assertEquals(listOf("m1"), awaitItem().map { it.mergeId })
            cancelAndIgnoreRemainingEvents()
        }
    }

    @Test
    fun otherClientsMergesAreNotShownAndTheSameMergeIsReplaced() = runTest {
        dao.insert(merge("m1", into = "keep", at = 1_000))
        dao.insert(merge("m2", into = "other", at = 2_000))
        // The same merge id again (an answer read twice): one row, the latest.
        dao.insert(merge("m1", into = "keep", at = 3_000, from = "c-again"))

        dao.observeInto("keep").test {
            val rows = awaitItem()
            assertEquals(listOf("m1"), rows.map { it.mergeId })
            assertEquals("c-again", rows.single().fromClientId)
            cancelAndIgnoreRemainingEvents()
        }
    }

    @Test
    fun clearOnSignOutRemovesEveryMerge() = runTest {
        dao.insert(merge("m1", into = "keep", at = 1_000))
        dao.insert(merge("m2", into = "other", at = 2_000))

        dao.clear()

        dao.observeInto("keep").test {
            assertEquals(emptyList<ClientMergeEntity>(), awaitItem())
            cancelAndIgnoreRemainingEvents()
        }
        dao.observeInto("other").test {
            assertEquals(emptyList<ClientMergeEntity>(), awaitItem())
            cancelAndIgnoreRemainingEvents()
        }
    }
}
