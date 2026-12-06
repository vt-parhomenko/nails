package ua.nails.core.datastore

import androidx.datastore.core.DataStore
import java.util.UUID
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map

/** Storage of the session token and the per-install device id. */
interface SessionStore {
    val session: Flow<StoredSession?>

    suspend fun currentSession(): StoredSession?

    /** Returns the stored device id, creating it on first use. */
    suspend fun deviceId(): String

    suspend fun save(session: StoredSession)

    /** Clears the session only if it still holds [token] (a newer login must not be wiped). */
    suspend fun clearIfToken(token: String)
}

/** [SessionStore] in DataStore, encrypted with Tink AEAD ([EncryptedStateSerializer]). */
@Singleton
internal class EncryptedSessionStore @Inject constructor(
    private val dataStore: DataStore<StoredState>,
) : SessionStore {
    override val session: Flow<StoredSession?> = dataStore.data.map { it.session }.distinctUntilChanged()

    override suspend fun currentSession(): StoredSession? = dataStore.data.first().session

    override suspend fun deviceId(): String {
        dataStore.data.first().deviceId?.let { return it }
        return dataStore.updateData { state ->
            if (state.deviceId != null) state else state.copy(deviceId = UUID.randomUUID().toString())
        }.deviceId!!
    }

    override suspend fun save(session: StoredSession) {
        dataStore.updateData { it.copy(session = session) }
    }

    override suspend fun clearIfToken(token: String) {
        dataStore.updateData { state -> if (state.session?.token == token) state.copy(session = null) else state }
    }
}
