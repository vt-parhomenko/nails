package ua.nails.core.datastore

import androidx.datastore.core.DataStoreFactory
import androidx.datastore.core.handlers.ReplaceFileCorruptionHandler
import com.google.crypto.tink.Aead
import com.google.crypto.tink.KeysetHandle
import com.google.crypto.tink.RegistryConfiguration
import com.google.crypto.tink.aead.AeadConfig
import com.google.crypto.tink.aead.PredefinedAeadParameters
import java.io.File
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.UnconfinedTestDispatcher
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder

@OptIn(ExperimentalCoroutinesApi::class)
class SessionStoreTest {
    @get:Rule
    val tmp = TemporaryFolder()

    private lateinit var file: File

    @Before
    fun setUp() {
        AeadConfig.register()
        file = File(tmp.root, "session.bin")
    }

    private fun newAead(): Aead =
        KeysetHandle.newBuilder()
            .addEntry(
                KeysetHandle.generateEntryFromParameters(PredefinedAeadParameters.AES256_GCM).withRandomId().makePrimary(),
            )
            .build()
            .getPrimitive(RegistryConfiguration.get(), Aead::class.java)

    private fun CoroutineScope.store(aead: Aead): SessionStore = EncryptedSessionStore(
        DataStoreFactory.create(
            serializer = EncryptedStateSerializer { aead },
            corruptionHandler = ReplaceFileCorruptionHandler { StoredState() },
            scope = this,
            produceFile = { file },
        ),
    )

    private val session = StoredSession(
        token = "1|secret-token",
        expiresAt = "2027-03-06T12:00:00+02:00",
        userName = "Олена",
        tenantName = "Студія Олени",
        timeZone = "Europe/Kyiv",
    )

    @Test
    fun savesSessionEncryptedAndKeepsDeviceIdAfterLogout() = runTest(UnconfinedTestDispatcher()) {
        val aead = newAead()
        val scope = CoroutineScope(coroutineContext + kotlinx.coroutines.Job())
        val store = scope.store(aead)

        val deviceId = store.deviceId()
        assertEquals(deviceId, store.deviceId())
        store.save(session)
        assertEquals(session, store.session.first())

        val raw = file.readBytes().decodeToString(throwOnInvalidSequence = false)
        assertFalse("token must not be stored in plain text", raw.contains("secret-token"))
        assertFalse("name must not be stored in plain text", raw.contains("Олена"))

        assertFalse(store.clearIfToken("other-token"))
        assertEquals(session, store.currentSession())
        assertTrue(store.clearIfToken(session.token))
        assertNull(store.currentSession())
        assertEquals(deviceId, store.deviceId())
        scope.cancel()
    }

    @Test
    fun profileUpdateAppliesOnlyToTheSameSignIn() = runTest(UnconfinedTestDispatcher()) {
        val scope = CoroutineScope(coroutineContext + kotlinx.coroutines.Job())
        val store = scope.store(newAead())
        store.save(session)

        assertFalse(store.updateIfToken("old-token") { it.copy(tenantMode = "studio") })
        assertEquals(session, store.currentSession())
        assertTrue(store.updateIfToken(session.token) { it.copy(tenantMode = "studio", staff = listOf(StoredStaff("s1", "Олена"))) })
        assertEquals("studio", store.currentSession()?.tenantMode)
        assertEquals(listOf(StoredStaff("s1", "Олена")), store.currentSession()?.staff)

        store.clearIfToken(session.token)
        assertFalse("a signed-out session is not brought back", store.updateIfToken(session.token) { it })
        assertNull(store.currentSession())
        scope.cancel()
    }

    @Test
    fun sessionOfAnOlderVersionIsReadWithDefaults() = runTest(UnconfinedTestDispatcher()) {
        val aead = newAead()
        // What build 1.1.9 wrote: no profile fields yet.
        val old = """{"device_id":"d1","session":{"token":"1|t","user_name":"Олена","time_zone":"Europe/Kyiv"}}"""
        file.writeBytes(aead.encrypt(old.encodeToByteArray(), "nails.session.v1".encodeToByteArray()))
        val scope = CoroutineScope(coroutineContext + kotlinx.coroutines.Job())

        val restored = scope.store(aead).currentSession()

        assertEquals(StoredSession(token = "1|t", userName = "Олена", timeZone = "Europe/Kyiv"), restored)
        scope.cancel()
    }

    @Test
    fun unreadableFileWithLostKeyStartsSignedOut() = runTest(UnconfinedTestDispatcher()) {
        val first = CoroutineScope(coroutineContext + kotlinx.coroutines.Job())
        first.store(newAead()).save(session)
        first.cancel()

        // Same file, different key: what happens after a reinstall or a Keystore reset.
        val second = CoroutineScope(coroutineContext + kotlinx.coroutines.Job())
        val store = second.store(newAead())
        assertNull(store.currentSession())
        second.cancel()
    }
}
